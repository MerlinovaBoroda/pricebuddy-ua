<?php

namespace App\Jobs;

use App\Models\Product;
use App\Models\Url;
use App\Notifications\ArchivePricesNotification;
use App\Services\ArchivePrices\ArchiveImportResult;
use App\Services\ArchivePrices\ArchivePriceImporter;
use App\Services\PriceFetcherService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Imports old prices of a product (see ArchivePriceImporter), one listing a job, so a
 * slow archive cannot run into the job timeout. The user gets one notice at the end.
 */
class ImportArchivePricesJob implements ShouldQueue
{
    use Dispatchable;
    use Queueable;

    public $tries = 1;

    public $timeout = PriceFetcherService::JOB_TIMEOUT;

    /**
     * @param  array<int, int>  $urlIds  The listings still to import; empty on the first job.
     * @param  array<string, mixed>  $total  The result so far.
     */
    public function __construct(
        public int $productId,
        public array $urlIds = [],
        public array $total = [],
        public bool $started = false,
    ) {}

    /**
     * Start an import, unless one already runs for this product.
     *
     * @return bool False when an import already runs.
     */
    public static function start(Product $product): bool
    {
        if (! Cache::add(self::lockKey($product->getKey()), true, now()->addHours(3))) {
            return false;
        }

        self::dispatch($product->getKey())->afterCommit();

        return true;
    }

    public static function isRunning(Product $product): bool
    {
        return Cache::has(self::lockKey($product->getKey()));
    }

    public function handle(ArchivePriceImporter $importer): void
    {
        $product = Product::find($this->productId);

        if (! $product) {
            Cache::forget(self::lockKey($this->productId));

            return;
        }

        $urlIds = $this->started ? $this->urlIds : $product->urls()->orderBy('id')->pluck('id')->all();
        $urlId = array_shift($urlIds);
        $total = ArchiveImportResult::fromArray($this->total);
        $url = $urlId ? Url::query()->whereKey($urlId)->where('product_id', $product->getKey())->first() : null;

        if ($url) {
            try {
                $total->add($importer->import($url));
            } catch (Throwable $e) {
                // One listing must not stop the import of the others.
                logger()->warning('Failed to import old prices: '.$e->getMessage(), ['url_id' => $url->getKey()]);
            }
        }

        // The archive asked to slow down: stop, and say so.
        if ($total->stopReason === ArchiveImportResult::STOP_RATE_LIMITED) {
            $urlIds = [];
        }

        $this->continueWith($product, $urlIds, $total);
    }

    /**
     * Laravel calls this on a timeout. Go on with the next listing.
     */
    public function failed(?Throwable $exception): void
    {
        $product = Product::find($this->productId);

        if ($product && $this->started && $this->urlIds !== []) {
            $this->continueWith($product, array_slice($this->urlIds, 1), ArchiveImportResult::fromArray($this->total));
        } else {
            Cache::forget(self::lockKey($this->productId));
        }
    }

    /**
     * @param  array<int, int>  $urlIds
     */
    protected function continueWith(Product $product, array $urlIds, ArchiveImportResult $total): void
    {
        if ($urlIds !== []) {
            Cache::put(self::lockKey($this->productId), true, now()->addHours(3));
            self::dispatch($this->productId, $urlIds, $total->toArray(), true);

            return;
        }

        if ($total->saved > 0) {
            $product->updatePriceCache();
            $product->updateInsightsCache();
        }

        Cache::forget(self::lockKey($this->productId));
        $product->user?->notify(new ArchivePricesNotification($product, $total));
    }

    protected static function lockKey(int $productId): string
    {
        return 'import-archive-prices:'.$productId;
    }
}
