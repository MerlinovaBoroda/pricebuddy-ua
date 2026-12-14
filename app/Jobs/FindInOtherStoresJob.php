<?php

namespace App\Jobs;

use App\Enums\SuggestionStatus;
use App\Models\Product;
use App\Models\Store;
use App\Notifications\OtherStoresNotification;
use App\Services\OtherStores\OtherStoreFinder;
use App\Services\PriceFetcherService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Find a product in other stores. Each job checks one store and then queues the next
 * one, so price checks run in between. The last job sends one summary.
 */
class FindInOtherStoresJob implements ShouldQueue
{
    use Dispatchable;
    use Queueable;

    public $tries = 1;

    public $timeout = PriceFetcherService::JOB_TIMEOUT;

    /**
     * @param  array<int, int>  $storeIds  Stores still to check.
     * @param  array<int, string>  $added  Names of the stores that were added.
     */
    public function __construct(
        public int $productId,
        public array $storeIds,
        public bool $notifyWhenEmpty = false,
        public array $added = [],
        public int $review = 0,
    ) {}

    /**
     * Start a search, unless one already runs for this product.
     *
     * @param  bool  $notifyWhenEmpty  Also tell the user when nothing was found.
     * @return bool False when a search already runs.
     */
    public static function start(Product $product, bool $notifyWhenEmpty = false, int $delaySeconds = 0): bool
    {
        if (! Cache::add(self::lockKey($product->getKey()), true, now()->addHours(2))) {
            return false;
        }

        // The stores are read when the job runs, after the product got its first listing.
        self::dispatch($product->getKey(), [], $notifyWhenEmpty)
            ->delay($delaySeconds ?: null)
            ->afterCommit();

        return true;
    }

    public function handle(OtherStoreFinder $finder): void
    {
        $product = Product::find($this->productId);

        if (! $product) {
            Cache::forget(self::lockKey($this->productId));

            return;
        }

        $storeIds = $this->storeIds ?: $finder->storeIds($product);
        $storeId = array_shift($storeIds);
        $store = $storeId ? Store::find($storeId) : null;

        if ($store) {
            try {
                $status = $finder->find($product, $store);

                if ($status === SuggestionStatus::Added) {
                    $this->added[] = $store->name;
                } elseif ($status === SuggestionStatus::Pending) {
                    $this->review++;
                }
            } catch (Throwable $e) {
                // One store must not stop the search in the others.
                logger()->warning("Failed to search $store->name: ".$e->getMessage(), ['product_id' => $product->getKey()]);
            }
        }

        $this->continueWith($product, $storeIds);
    }

    /**
     * Laravel calls this on a timeout, for example while a list is downloaded.
     */
    public function failed(?Throwable $exception): void
    {
        $product = Product::find($this->productId);

        if ($product && $this->storeIds !== []) {
            $this->continueWith($product, array_slice($this->storeIds, 1));
        } else {
            Cache::forget(self::lockKey($this->productId));
        }
    }

    /**
     * @param  array<int, int>  $storeIds
     */
    protected function continueWith(Product $product, array $storeIds): void
    {
        if ($storeIds !== []) {
            Cache::put(self::lockKey($this->productId), true, now()->addHours(2));
            self::dispatch($this->productId, $storeIds, $this->notifyWhenEmpty, $this->added, $this->review);

            return;
        }

        Cache::forget(self::lockKey($this->productId));

        if ($this->added !== [] || $this->review > 0 || $this->notifyWhenEmpty) {
            $product->user?->notify(new OtherStoresNotification($product, $this->added, $this->review));
        }
    }

    protected static function lockKey(int $productId): string
    {
        return 'find-in-other-stores:'.$productId;
    }
}
