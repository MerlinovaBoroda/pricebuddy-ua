<?php

namespace App\Console\Commands;

use App\Jobs\FindInOtherStoresJob;
use App\Models\Product;
use App\Models\Store;
use App\Services\OtherStores\ProductLists;
use App\Settings\AppSettings;
use Illuminate\Console\Command;
use Throwable;

class FindInOtherStores extends Command
{
    const COMMAND = 'buddy:find-in-other-stores';

    protected $signature = self::COMMAND;

    protected $description = 'Download the product lists of stores again and look for tracked products in other stores';

    public function handle(ProductLists $lists): int
    {
        if (! AppSettings::new()->find_in_other_stores) {
            $this->components->info('The search in other stores is off.');

            return self::SUCCESS;
        }

        $domains = Store::query()->domainFilter(array_keys((array) config('product_lists.stores')))->get()
            ->map(fn (Store $store): ?string => $lists->domainFor($store))
            ->filter()
            ->unique();

        foreach ($domains as $domain) {
            if ($lists->isFresh($domain)) {
                continue;
            }

            try {
                $this->components->info($domain.': '.$lists->refresh($domain).' links');
            } catch (Throwable $e) {
                $this->components->error($domain.': '.$e->getMessage());
                logger()->warning("Failed to download the product list of $domain: ".$e->getMessage());
            }
        }

        Product::query()->published()->where('paused', false)->eachById(
            fn (Product $product): bool => FindInOtherStoresJob::start($product) || true
        );

        return self::SUCCESS;
    }
}
