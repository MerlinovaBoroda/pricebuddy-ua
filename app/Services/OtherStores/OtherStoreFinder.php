<?php

namespace App\Services\OtherStores;

use App\Dto\PriceCacheDto;
use App\Enums\ListingMatch;
use App\Enums\SuggestionReason;
use App\Enums\SuggestionStatus;
use App\Models\ListingSuggestion;
use App\Models\Product;
use App\Models\Store;
use App\Models\Url;
use App\Services\CurrencyConverter;
use App\Services\Helpers\CurrencyHelper;
use App\Services\ScrapeUrl;
use App\Settings\AppSettings;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Sleep;
use Throwable;

/**
 * Looks for a tracked product in one other store. The same product is added at once, a
 * similar one waits for the user.
 */
class OtherStoreFinder
{
    /** Pages fetched from one store for one product. */
    public const int MAX_PAGES = 3;

    /** A price outside these parts of the current price needs a review. */
    protected const float LOWEST_PRICE = 0.5;

    protected const float HIGHEST_PRICE = 2.0;

    public function __construct(protected ProductLists $lists) {}

    public static function new(): self
    {
        return resolve(static::class);
    }

    /**
     * Stores that publish a product list and do not have this product yet.
     *
     * @return array<int, int>
     */
    public function storeIds(Product $product): array
    {
        return Store::query()
            ->domainFilter(array_keys((array) config('product_lists.stores')))
            ->whereNotIn('id', $product->urls()->select('store_id'))
            ->orderBy('id')
            ->pluck('id')
            ->all();
    }

    /**
     * @return SuggestionStatus|null Added, Pending, or null when nothing new was found.
     */
    public function find(Product $product, Store $store): ?SuggestionStatus
    {
        $domain = $this->lists->domainFor($store);

        if ($domain === null || $product->urls()->where('store_id', $store->getKey())->exists() || ! $this->ensureList($domain)) {
            return null;
        }

        $result = null;

        foreach ($this->lists->find($domain, new ProductName($product->title), self::MAX_PAGES) as $url) {
            $normalized = Url::normalizeForMatch($url);

            if (ListingSuggestion::query()->where(['product_id' => $product->getKey(), 'url_normalized' => $normalized])->exists()) {
                continue;
            }

            $status = $this->check($product, $store, $url, $normalized);
            Sleep::for(AppSettings::new()->sleep_seconds_between_scrape)->seconds();

            if ($status === SuggestionStatus::Added) {
                return $status;
            }

            if ($status === SuggestionStatus::Pending) {
                $result = $status;
            }
        }

        return $result;
    }

    protected function check(Product $product, Store $store, string $url, string $normalized): ?SuggestionStatus
    {
        $scrape = ScrapeUrl::new($url)->setSendUiNotifications(false)->scrape(['store' => $store]);
        $title = ScrapeUrl::preSaveCleanTitle((string) data_get($scrape, 'title'), $store->name);

        // The page could not be read, so it can be tried again on the next search.
        if (blank($title) || data_get($scrape, ScrapeUrl::NOT_FOUND_KEY)) {
            return null;
        }

        $match = NameMatcher::match($product->title, $title);
        $price = CurrencyHelper::toFloat(data_get($scrape, 'price'), locale: $store->locale, iso: $store->currency) ?: null;
        $currency = $store->currency;
        $isPriceClose = $this->isPriceClose($product, $price, $currency);

        $status = match (true) {
            // Only a similar name and a very different price: a part or an accessory.
            $match === ListingMatch::Different,
            $match === ListingMatch::Partial && $isPriceClose === false => SuggestionStatus::Ignored,
            $match === ListingMatch::Exact && $isPriceClose => SuggestionStatus::Added,
            default => SuggestionStatus::Pending,
        };

        // The page was just read, so this uses the cached copy of it.
        if ($status === SuggestionStatus::Added && ! Url::createFromUrl($url, $product->getKey(), $product->user_id, createStore: false)) {
            return null;
        }

        ListingSuggestion::query()->create([
            'product_id' => $product->getKey(),
            'store_id' => $store->getKey(),
            'url' => $url,
            'url_normalized' => $normalized,
            'title' => $title,
            'price' => $price,
            'currency' => $currency,
            'status' => $status,
            'reason' => match (true) {
                $status !== SuggestionStatus::Pending => null,
                $match === ListingMatch::Exact => SuggestionReason::Price,
                default => SuggestionReason::Name,
            },
        ]);

        return $status;
    }

    /**
     * False when the price shows that it can be another product, such as a spare part or
     * a pack. Null when the currencies cannot be compared. A page without a price, or a
     * product without one, has nothing to compare.
     */
    protected function isPriceClose(Product $product, ?float $price, string $currency): ?bool
    {
        $current = $product->getPriceCache()
            ->filter(fn (PriceCacheDto $cache): bool => $cache->getUnitPrice() > 0);

        if ($price === null || $current->isEmpty()) {
            return true;
        }

        $converter = CurrencyConverter::new();

        if ($converter->shouldConvert($currency)) {
            $price = $converter->convert($price, $currency);
            $currency = $converter->targetCurrency();
        }

        $median = $current->filter(fn (PriceCacheDto $cache): bool => $cache->getCurrency() === $currency)
            ->map(fn (PriceCacheDto $cache): float => $cache->getUnitPrice())
            ->median();

        if ($price === null || $median === null) {
            return null;
        }

        return $price >= $median * self::LOWEST_PRICE
            && $price <= $median * self::HIGHEST_PRICE;
    }

    /**
     * Download the list when there is none yet. The weekly command keeps it fresh.
     */
    protected function ensureList(string $domain): bool
    {
        if ($this->lists->exists($domain)) {
            return true;
        }

        // After a failure, wait, so that each product does not start the download again.
        if (Cache::has($failed = 'product-list-failed:'.$domain)) {
            return false;
        }

        try {
            $this->lists->refresh($domain);

            return true;
        } catch (Throwable $e) {
            Cache::put($failed, true, now()->addHours(12));
            logger()->warning("Failed to download the product list of $domain: ".$e->getMessage());

            return false;
        }
    }
}
