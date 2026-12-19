<?php

namespace App\Services\Scrapers\Providers\Badseller;

use App\Services\Scrapers\Providers\ProductApiScraper;
use App\Services\Scrapers\ReportsSourceDate;
use App\Services\ScrapeUrl;
use Carbon\CarbonInterface;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Sleep;
use RuntimeException;
use Throwable;

/**
 * Reads the BADSELLER API, which the site itself uses. Its owner allows a few requests a
 * day with pauses, and warned that the addresses or the format can change. So an answer
 * is kept until the next nightly update, requests wait for each other, and an answer that
 * does not look exactly as expected gives an error and never a price.
 */
class BadsellerScraper extends ProductApiScraper implements ReportsSourceDate
{
    /** The site updates its prices once a day, at about 01:00 in Kyiv. */
    public const string TIMEZONE = 'Europe/Kyiv';

    protected const int UPDATED_BY_HOUR = 2;

    /** Seconds between two requests, for all jobs and pages together. */
    protected const int PAUSE_SECONDS = 5;

    /** A missing product or an unknown format does not change within minutes. */
    protected const int LASTING_ERROR_MINUTES = 60;

    /** Long enough to skip the repeated attempts of one check, not a later retry. */
    protected const int ERROR_MINUTES = 5;

    protected const string LAST_REQUEST_KEY = 'badseller:last-request';

    protected const array IN_STOCK = ['available', 'limited'];

    protected const array OUT_OF_STOCK = ['out_of_stock', 'unavailable', 'waiting_for_supply'];

    public function get(): static
    {
        // fetch() has its own cache, which a retry or "Check now" does not skip.
        $this->useCache = false;

        return parent::get();
    }

    public function getSourceDate(): ?CarbonInterface
    {
        $date = data_get(json_decode($this->body, true), 'source_date');

        return is_string($date) ? Carbon::parse($date) : null;
    }

    protected function fetch(array $request): ?string
    {
        $key = 'badseller-api:'.$request['endpoint'];

        if (is_array($cached = Cache::get($key))) {
            if (isset($cached['error'])) {
                $this->errors[] = $cached['error'];
            }

            return $cached['body'] ?? null;
        }

        try {
            $response = $this->send($request['endpoint']);
        } catch (Throwable $e) {
            $error = $this->fail(__(':provider API request failed: :reason', ['provider' => $this->provider->label(), 'reason' => $e->getMessage()]), 0);
            Cache::put($key, ['error' => $error], now()->addMinutes(self::ERROR_MINUTES));

            return null;
        }

        if ($response->redirect() || ! $response->successful()) {
            $isMissing = $response->status() === 404;
            $message = $isMissing && str_starts_with($request['endpoint'], BadsellerProvider::CARD_ENDPOINT)
                ? __('BADSELLER has no such alcohol card, so its price cannot be tracked.')
                : $this->provider->errorMessage($response, null);
            $error = $this->fail($message, $response->status());
            Cache::put($key, ['error' => $error], now()->addMinutes($isMissing ? self::LASTING_ERROR_MINUTES : self::ERROR_MINUTES));

            return null;
        }

        try {
            $number = basename($request['endpoint']);
            $product = str_starts_with($request['endpoint'], BadsellerProvider::CARD_ENDPOINT)
                ? self::parseCard($response->json(), $number)
                : self::parseProduct($response->json(), $number);
            $body = json_encode($product, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        } catch (Throwable $e) {
            $error = $this->fail(__('BADSELLER changed the format of its data, so the price could not be read: :reason', ['reason' => $e->getMessage()]), $response->status());
            Cache::put($key, ['error' => $error], now()->addMinutes(self::LASTING_ERROR_MINUTES));

            return null;
        }

        Cache::put($key, ['body' => $body], self::nextUpdate());

        return $body;
    }

    /**
     * Send one request, at least PAUSE_SECONDS after the previous one.
     */
    protected function send(string $endpoint): Response
    {
        return Cache::lock('badseller:request', 120)->block(60, function () use ($endpoint): Response {
            $last = Cache::get(self::LAST_REQUEST_KEY);
            $wait = is_numeric($last) ? (int) $last + self::PAUSE_SECONDS * 1000 - now()->getTimestampMs() : 0;

            if ($wait > 0) {
                Sleep::for(min($wait, self::PAUSE_SECONDS * 1000))->milliseconds();
            }

            try {
                return $this->getRequest()->get($endpoint);
            } finally {
                Cache::put(self::LAST_REQUEST_KEY, now()->getTimestampMs(), now()->addMinute());
            }
        });
    }

    /**
     * When the site has new prices: the next 02:00 in Kyiv.
     */
    protected static function nextUpdate(): CarbonInterface
    {
        $update = now(self::TIMEZONE)->setTime(self::UPDATED_BY_HOUR, 0);

        return $update->isFuture() ? $update : $update->addDay();
    }

    /**
     * A Rozetka product: GET /api/products/{number}.
     *
     * @return array{title: string, price: string, currency: string, out_of_stock: bool, image: ?string, source_date: ?string, history: list<array{date: string, price: float}>}
     *
     * @throws RuntimeException When the answer does not have the expected product.
     */
    public static function parseProduct(mixed $json, string $number): array
    {
        $product = is_array($json) && ($json['success'] ?? null) === true ? ($json['data'] ?? null) : null;

        if (! is_array($product)) {
            throw new RuntimeException('The answer has no product.');
        }

        $price = $product['price'] ?? null;
        $title = $product['title'] ?? null;
        $status = $product['sell_status'] ?? null;
        $records = $product['prices'] ?? [];

        if ((string) ($product['source_id'] ?? '') !== $number) {
            throw new RuntimeException('The answer is about another product.');
        }

        if (! is_string($title) || trim($title) === '' || ! self::isPrice($price)) {
            throw new RuntimeException('The answer has no title or price.');
        }

        if (! in_array($status, [...self::IN_STOCK, ...self::OUT_OF_STOCK], true)) {
            throw new RuntimeException('Unknown stock status: '.json_encode($status));
        }

        // A bad history record must not stop the check of today's price.
        $history = collect(is_array($records) ? $records : [])
            ->filter(fn (mixed $record): bool => is_array($record)
                && self::isPrice($record['price'] ?? null)
                && is_string($record['created_at'] ?? null)
                && strtotime($record['created_at']) !== false)
            ->map(fn (array $record): array => ['date' => $record['created_at'], 'price' => (float) $record['price']])
            ->values()
            ->all();

        // A new history record does not always change the date of the product itself.
        $updated = $product['updated_at'] ?? null;
        $dates = array_filter(
            [$updated, ...array_column($history, 'date')],
            fn (mixed $date): bool => is_string($date) && strtotime($date) !== false,
        );

        return [
            'title' => trim($title),
            'price' => (string) $price,
            'currency' => 'UAH',
            'out_of_stock' => in_array($status, self::OUT_OF_STOCK, true),
            'image' => is_string($product['image'] ?? null) ? $product['image'] : null,
            // All dates have the same ISO form, so the largest text is the newest date.
            'source_date' => $dates === [] ? null : max($dates),
            'history' => $history,
        ];
    }

    /**
     * An alcohol card with the prices of several shops: GET /api/alcohol-product/{id}.
     *
     * The price of the card is the lowest one in stock. A shop can list the product more
     * than once, eg for each of its branches, so each shop gets its lowest price too.
     *
     * @return array{title: string, price: ?string, currency: string, out_of_stock: bool, image: ?string, source_date: null, shops: list<array{id: string, name: string, price: float, in_stock: bool}>}
     *
     * @throws RuntimeException When the answer does not have the expected card.
     */
    public static function parseCard(mixed $json, string $id): array
    {
        $info = data_get($json, 'data.productInfo');
        $listings = data_get($json, 'data.products');
        $title = data_get($info, 'nameNormalized') ?: data_get($info, 'name');

        if (! is_array($info) || ! is_array($listings)) {
            throw new RuntimeException('The answer has no product.');
        }

        if ((string) ($info['id'] ?? '') !== $id) {
            throw new RuntimeException('The answer is about another product.');
        }

        if (! is_string($title) || trim($title) === '') {
            throw new RuntimeException('The answer has no title.');
        }

        $shops = [];

        foreach ($listings as $shopId => $offers) {
            $name = data_get($json, "data.shops.$shopId.name");

            if (! is_string($name) || trim($name) === '' || ! is_array($offers)) {
                throw new RuntimeException('A shop has no name or no offers.');
            }

            $offers = collect($offers)->map(function (mixed $offer): array {
                if (! is_array($offer) || ! is_bool($offer['isAvailable'] ?? null) || ! array_key_exists('price', $offer)) {
                    throw new RuntimeException('An offer has no price or stock.');
                }

                return [
                    'price' => self::isPrice($offer['price']) ? (float) $offer['price'] : null,
                    // Some offers are marked as available but not on sale.
                    'in_stock' => $offer['isAvailable'] && ($offer['sellStatus'] ?? 1) !== 0,
                ];
            })->whereNotNull('price');

            if ($offers->isEmpty()) {
                continue;
            }

            $inStock = $offers->where('in_stock', true);

            $shops[] = [
                'id' => (string) $shopId,
                'name' => trim($name),
                'price' => ($inStock->isNotEmpty() ? $inStock : $offers)->min('price'),
                'in_stock' => $inStock->isNotEmpty(),
            ];
        }

        $inStock = collect($shops)->where('in_stock', true);
        $lowest = ($inStock->isNotEmpty() ? $inStock : collect($shops))->min('price');

        return [
            'title' => trim($title),
            'price' => $lowest === null ? null : (string) $lowest,
            'currency' => 'UAH',
            'out_of_stock' => $inStock->isEmpty(),
            'image' => is_string($info['image'] ?? null) ? $info['image'] : null,
            'source_date' => null,
            'shops' => $shops,
        ];
    }

    protected static function isPrice(mixed $price): bool
    {
        return is_numeric($price) && $price > 0;
    }

    /**
     * @return array<string, mixed>
     */
    protected function fail(string $message, int $code): array
    {
        $error = ['message' => $message, 'code' => $code, ScrapeUrl::PROVIDER_ERROR_KEY => true];
        $this->errors[] = $error;
        logger()->error('Scraper provider error', ['provider' => $this->provider->key(), 'error' => $message]);

        return $error;
    }
}
