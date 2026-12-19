<?php

namespace App\Services\ArchivePrices;

use App\Dto\StandardStrategyDto;
use App\Models\Price;
use App\Models\Url;
use App\Services\Helpers\CurrencyHelper;
use App\Services\SchemaOrgService;
use App\Services\Scrapers\Providers\Badseller\BadsellerProvider;
use App\Services\Scrapers\Providers\Badseller\BadsellerScraper;
use App\Services\Scrapers\Providers\ScraperProviderRegistry;
use App\Services\StrategyExtractor;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Jez500\WebScraperForLaravel\WebScraperFake;
use Throwable;

/**
 * Imports old prices of one listing: for Rozetka from the price history of BADSELLER, for
 * other stores from copies of the page in the Internet Archive.
 *
 * Only days before the listing's first own check are filled, one price a day. Prices
 * are saved quietly, so they send no alerts. The caller rebuilds the product caches.
 */
class ArchivePriceImporter
{
    /** A price below this share of the listing's usual price is a wrong reading. */
    public const float LOW_FACTOR = 0.4;

    /** A price above this many times the listing's usual price is a wrong reading. */
    public const float HIGH_FACTOR = 2.5;

    /** From this many prices on, a BADSELLER history counts for the usual price too. */
    protected const int MIN_HISTORY = 5;

    /** Stop a listing after this many failed copies in a row. */
    protected const int MAX_FAILURES_IN_A_ROW = 3;

    protected bool $sentRequest = false;

    public function import(Url $url): ArchiveImportResult
    {
        $result = new ArchiveImportResult;
        $store = $url->store;
        $product = $url->product;

        if (! $store || ! $product) {
            return $result;
        }

        /** @var ?Price $firstCheck */
        $firstCheck = $url->prices()->whereNull('prices.source')->reorder()->oldest('created_at')->first();

        // Without a check of its own, a listing has no usual price to compare with.
        if (! $firstCheck) {
            $result->skippedListings++;

            return $result;
        }

        $from = now()->subDays((int) config('price_buddy.archive_import.days', 365))->startOfDay();
        $until = $firstCheck->created_at->copy()->startOfDay();

        if ($until->lte($from)) {
            return $result;
        }

        $taken = $url->prices()->reorder()->where('created_at', '>=', $from)->pluck('created_at')
            ->map(fn ($date): string => Carbon::parse($date)->toDateString())
            ->flip();

        $isFree = fn (CarbonInterface $date): bool => $date->gte($from)
            && $date->lt($until)
            && ! $taken->has($date->toDateString());

        if ($store->scraper_service === BadsellerProvider::KEY) {
            $found = $this->badsellerHistory($url, $result)->filter(fn (array $item): bool => $isFree($item['date']))->values()->all();
            $source = Price::SOURCE_BADSELLER;
        } else {
            $found = $this->pricesOnCopies($url, $from, $until, $isFree, $result);
            $source = Price::SOURCE_ARCHIVE;
        }

        $found = $this->withoutWrongPrices($found, $url, $result, $source);

        foreach ($found as $item) {
            $this->save($url, $item['price'], $item['date'], $source);
            $result->saved++;
        }

        return $result;
    }

    /**
     * The prices on the copies of the listing's page in the Internet Archive.
     *
     * @param  Closure(CarbonInterface): bool  $isFree  Whether a day can get an old price.
     * @return array<int, array{date: Carbon, price: float}>
     */
    protected function pricesOnCopies(Url $url, CarbonInterface $from, CarbonInterface $until, Closure $isFree, ArchiveImportResult $result): array
    {
        $copies = $this->listCopies($url->url, $from, $until->copy()->subDay(), $result);

        $copies = $copies->filter(fn (array $copy): bool => $isFree($copy['date']));
        $copies = $this->spread($copies->values(), (int) config('price_buddy.archive_import.max_copies', 30));

        $found = [];
        $failures = 0;

        foreach ($copies as $copy) {
            if ($result->stopReason !== null) {
                break;
            }

            $html = $this->fetchCopy($copy['timestamp'], $copy['original'], $result);

            if ($html === null) {
                if ($result->stopReason === null && ++$failures >= self::MAX_FAILURES_IN_A_ROW) {
                    $result->stopReason = ArchiveImportResult::STOP_UNREACHABLE;
                }

                continue;
            }

            $failures = 0;
            $price = $this->readPrice($html, $url);

            if ($price === null) {
                $result->copiesWithoutPrice++;

                continue;
            }

            $found[] = ['date' => $copy['date'], 'price' => $price];
        }

        return $found;
    }

    /**
     * The price history that BADSELLER keeps for a Rozetka product, one price a day. It
     * comes with the answer for today's price, so it usually needs no request. Alcohol
     * cards have no history.
     *
     * @return Collection<int, array{date: Carbon, price: float}>
     */
    protected function badsellerHistory(Url $url, ArchiveImportResult $result): Collection
    {
        if (BadsellerProvider::productNumber($url->url) === null) {
            return collect();
        }

        $provider = resolve(ScraperProviderRegistry::class)->get(BadsellerProvider::KEY);
        $answer = $provider?->isEnabled() ? json_decode($provider->makeScraper()->from($url->url)->get()->getBody(), true) : null;

        if (! is_array($answer)) {
            $result->stopReason = ArchiveImportResult::STOP_BADSELLER;

            return collect();
        }

        return collect($answer['history'] ?? [])
            ->map(fn (array $record): array => [
                // A record has the midnight that starts its day in Kyiv. Noon keeps the
                // same day in the time zones near it.
                'date' => Carbon::parse($record['date'])->setTimezone(BadsellerScraper::TIMEZONE)->setTime(12, 0)->setTimezone(config('app.timezone')),
                'price' => (float) $record['price'],
            ])
            // Of two records on one day, the later one counts.
            ->keyBy(fn (array $item): string => $item['date']->toDateString())
            ->values();
    }

    /**
     * The copies of a page, one a day, oldest first.
     *
     * @return Collection<int, array{timestamp: string, original: string, date: Carbon}>
     */
    protected function listCopies(string $pageUrl, CarbonInterface $from, CarbonInterface $to, ArchiveImportResult $result): Collection
    {
        // The filter parameter repeats, so the query is built by hand.
        $query = implode('&', [
            'url='.rawurlencode($pageUrl),
            'from='.$from->format('Ymd'),
            'to='.$to->format('Ymd'),
            'filter=statuscode:200',
            'filter=mimetype:text/html',
            'fl=timestamp,original',
            'collapse=timestamp:8',
        ]);

        $response = $this->get(config('price_buddy.archive_import.cdx_url').'?'.$query, $result);

        if (! $response?->successful()) {
            return collect();
        }

        return collect(preg_split('/\R/', trim($response->body())) ?: [])
            ->map(fn (string $line): array => preg_split('/\s+/', trim($line)) ?: [])
            ->filter(fn (array $parts): bool => count($parts) >= 2 && preg_match('/^\d{14}$/', $parts[0]) === 1)
            ->map(fn (array $parts): array => [
                'timestamp' => $parts[0],
                'original' => $parts[1],
                // The archive gives times in UTC.
                'date' => Carbon::createFromFormat('YmdHis', $parts[0], 'UTC')->setTimezone(config('app.timezone')),
            ])
            ->values();
    }

    protected function fetchCopy(string $timestamp, string $original, ArchiveImportResult $result): ?string
    {
        $copyUrl = strtr((string) config('price_buddy.archive_import.copy_url'), [
            '{timestamp}' => $timestamp,
            '{url}' => $original,
        ]);

        $response = $this->get($copyUrl, $result);

        if (! $response?->successful()) {
            return null;
        }

        $body = $response->body();

        // Some copies keep the compression of the original answer.
        if (str_starts_with($body, "\x1f\x8b")) {
            $body = @gzdecode($body) ?: '';
        }

        return $body !== '' ? $body : null;
    }

    /**
     * One request to the archive, after the pause. A "too many requests" answer stops the
     * whole import.
     */
    protected function get(string $requestUrl, ArchiveImportResult $result): ?Response
    {
        if ($this->sentRequest) {
            Sleep::for((int) config('price_buddy.archive_import.pause_seconds', 5))->seconds();
        }
        $this->sentRequest = true;

        try {
            $response = $this->client()->get($requestUrl);
        } catch (ConnectionException) {
            return null;
        }

        if ($response->status() === 429) {
            $result->stopReason = ArchiveImportResult::STOP_RATE_LIMITED;

            return null;
        }

        return $response;
    }

    protected function client(): PendingRequest
    {
        return Http::withUserAgent((string) config('price_buddy.archive_import.user_agent'))
            ->timeout((int) config('price_buddy.archive_import.timeout_seconds', 30))
            ->connectTimeout(10);
    }

    /**
     * The price on an old copy: with the store's own price rule first, then with the
     * product data that most shops put in the page.
     */
    public function readPrice(string $html, Url $url): ?float
    {
        $store = $url->store;
        $page = (new WebScraperFake)->setBody($html);
        $value = null;

        $slot = $store?->scrape_strategy->price ?? null;
        if ($slot instanceof StandardStrategyDto) {
            try {
                $value = StrategyExtractor::extract($page, $slot, 'price');
            } catch (Throwable) {
                // A rule for an API answer, such as JSON paths, does not fit a web page.
                $value = null;
            }
        }

        if (blank($value)) {
            try {
                $value = SchemaOrgService::parseSchemaOrg($page->getSchemaOrg(), 'price')
                    ?? SchemaOrgService::parseMicrodata($html, 'price');
            } catch (Throwable) {
                $value = null;
            }
        }

        if (blank($value)) {
            return null;
        }

        $price = CurrencyHelper::toFloat($value, locale: $store?->locale, iso: $store?->currency);

        return $price !== null && $price > 0 ? $price : null;
    }

    /**
     * Drop the readings outside the product's price range and the ones far from the
     * listing's usual price.
     *
     * @param  array<int, array{date: Carbon, price: float}>  $found
     * @return array<int, array{date: Carbon, price: float}>
     */
    protected function withoutWrongPrices(array $found, Url $url, ArchiveImportResult $result, string $source): array
    {
        $usual = $this->median($url->prices()->whereNull('prices.source')->reorder()->latest('created_at')->limit(60)->pluck('scraped_price')
            ->map(fn ($price): float => (float) $price)->filter(fn (float $price): bool => $price > 0)
            // A long history says more about the usual price than the first few checks, eg
            // when the product was added during a sale.
            ->merge($source === Price::SOURCE_BADSELLER && count($found) >= self::MIN_HISTORY ? array_column($found, 'price') : [])
            ->all());

        $kept = [];
        foreach ($found as $item) {
            $price = $item['price'];
            $outsideRange = $url->product?->priceOutsideRange($price, $url->store?->currency);
            $farFromUsual = $usual !== null && ($price < $usual * self::LOW_FACTOR || $price > $usual * self::HIGH_FACTOR);

            if ($outsideRange || $farFromUsual) {
                $result->rejected++;

                continue;
            }

            $kept[] = $item;
        }

        return $kept;
    }

    /**
     * @param  array<int, float>  $values
     */
    protected function median(array $values): ?float
    {
        if ($values === []) {
            return null;
        }

        sort($values);
        $middle = intdiv(count($values), 2);

        return count($values) % 2 ? $values[$middle] : ($values[$middle - 1] + $values[$middle]) / 2;
    }

    /**
     * At most $max copies, spread evenly over the whole period.
     *
     * @param  Collection<int, array{timestamp: string, original: string, date: Carbon}>  $copies
     * @return Collection<int, array{timestamp: string, original: string, date: Carbon}>
     */
    protected function spread(Collection $copies, int $max): Collection
    {
        $count = $copies->count();

        if ($max <= 0 || $count <= $max) {
            return $copies;
        }

        if ($max === 1) {
            return collect([$copies->last()]);
        }

        return collect(range(0, $max - 1))
            ->map(fn (int $i) => $copies[(int) round($i * ($count - 1) / ($max - 1))])
            ->values();
    }

    /**
     * Save one old price the way a check saves it, without events: an imported price is
     * not news, so it sends no alert.
     */
    protected function save(Url $url, float $pagePrice, Carbon $date, string $source): void
    {
        $store = $url->store;
        $priceFactor = $url->price_factor ?: 1;
        $adjusted = $store?->adjustPrice($pagePrice, null, (bool) $url->ignore_shipping);
        $total = $adjusted->total ?? $pagePrice;

        /** @var Price $price */
        $price = $url->prices()->make([
            'price' => $total,
            'scraped_price' => $pagePrice,
            'unit_price' => $total / $priceFactor,
            'price_factor' => $priceFactor,
            'price_adjustments' => $adjusted?->toStorageArray(),
            'store_id' => $url->store_id,
            'source' => $source,
        ]);
        $price->created_at = $date;
        $price->updated_at = now();
        $price->saveQuietly();
    }
}
