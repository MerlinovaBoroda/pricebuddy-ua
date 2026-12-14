<?php

namespace App\Filament\Resources\ProductResource\Actions;

use App\Jobs\FindInOtherStoresJob;
use App\Models\Product;
use App\Services\OtherStores\OtherStoreFinder;
use Filament\Actions\Action;
use Filament\Notifications\Notification;

/**
 * Search for the product in the other stores, in the background.
 */
class FindInOtherStoresAction extends Action
{
    public static function getDefaultName(): ?string
    {
        return 'find_in_other_stores';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->label(__('Find stores'));

        $this->icon('heroicon-o-building-storefront');

        $this->color('gray');

        $this->action(function (OtherStoreFinder $finder): void {
            /** @var Product $product */
            $product = $this->getRecord();

            if ($finder->storeIds($product) === []) {
                Notification::make()
                    ->title(__('No more stores to search'))
                    ->body(__('This product is already tracked in every store that can be searched.'))
                    ->info()
                    ->send();

                return;
            }

            $started = FindInOtherStoresJob::start($product, notifyWhenEmpty: true);

            Notification::make()
                ->title($started ? __('Searching other stores in the background') : __('A search for this product is already running'))
                ->body(__('You get a notification when it is done. The first search takes longer.'))
                ->status($started ? 'success' : 'info')
                ->send();
        });
    }
}
