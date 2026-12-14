<?php

namespace App\Services\Scrapers\Providers\Badseller;

use App\Services\Scrapers\Providers\ProductApiScraper;
use App\Services\Scrapers\ReportsSourceDate;
use App\Services\ScrapeUrl;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Throwable;

/**
 * Turns a BADSELLER product page into the JSON that ProductApiScraper reads.
 */
class BadsellerScraper extends ProductApiScraper implements ReportsSourceDate
{
    /** The site records prices once a day, so a page is read at most this often. */
    protected const int CACHE_HOURS = 6;

    protected const int MISSING_CACHE_HOURS = 1;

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
        $key = 'badseller:'.$request['endpoint'];

        if (is_array($cached = Cache::get($key))) {
            if (isset($cached['error'])) {
                $this->errors[] = $cached['error'];
            }

            return $cached['body'] ?? null;
        }

        try {
            $response = $this->getRequest()->accept('text/html')->get($request['endpoint']);
        } catch (Throwable $e) {
            $this->fail(__(':provider API request failed: :reason', ['provider' => $this->provider->label(), 'reason' => $e->getMessage()]), 0);

            return null;
        }

        if ($response->redirect() || ! $response->successful()) {
            $error = $this->fail($this->provider->errorMessage($response, null), $response->status());

            if ($response->status() === 404) {
                Cache::put($key, ['error' => $error], now()->addHours(self::MISSING_CACHE_HOURS));
            }

            return null;
        }

        try {
            $product = self::parse($response->body(), basename($request['endpoint']));
            $body = json_encode($product, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        } catch (Throwable $e) {
            $this->fail(__('The BADSELLER page could not be read: :reason', ['reason' => $e->getMessage()]), $response->status());

            return null;
        }

        Cache::put($key, ['body' => $body], now()->addHours(self::CACHE_HOURS));

        return $body;
    }

    /**
     * @return array{title: string, price: string, currency: string, out_of_stock: bool, image: ?string, source_date: ?string}
     *
     * @throws RuntimeException When the page does not have the expected product.
     */
    public static function parse(string $html, string $number): array
    {
        if (preg_match('~<script>\s*(window\.__NUXT__=.*?)</script>~s', $html, $match) !== 1) {
            throw new RuntimeException('The page has no state script.');
        }

        $product = (new ScriptValueReader($match[1]))->objectAfter('product:');
        $price = $product['price'] ?? null;
        $title = $product['title'] ?? null;
        $status = $product['sell_status'] ?? null;

        if ((string) ($product['source_id'] ?? '') !== $number) {
            throw new RuntimeException('The page shows another product.');
        }

        if (! is_string($title) || trim($title) === '' || ! is_numeric($price) || $price <= 0) {
            throw new RuntimeException('The page has no title or price.');
        }

        if (! in_array($status, [...self::IN_STOCK, ...self::OUT_OF_STOCK], true)) {
            throw new RuntimeException('Unknown stock status: '.json_encode($status));
        }

        // A new history record does not always change the date of the product itself.
        $dates = array_filter([
            $product['updated_at'] ?? null,
            ...array_column(array_filter((array) ($product['prices'] ?? []), is_array(...)), 'created_at'),
        ], is_string(...));

        return [
            'title' => trim($title),
            'price' => (string) $price,
            'currency' => 'UAH',
            'out_of_stock' => in_array($status, self::OUT_OF_STOCK, true),
            'image' => is_string($product['image'] ?? null) ? $product['image'] : null,
            // All dates have the same ISO form, so the largest text is the newest date.
            'source_date' => $dates === [] ? null : max($dates),
        ];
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
