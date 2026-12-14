<?php

namespace App\Notifications;

use App\Filament\Resources\ListingSuggestionResource;
use App\Models\Product;
use Filament\Notifications\Actions\Action;
use Filament\Notifications\Notification as DatabaseNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;

/**
 * The result of one search for a product in other stores.
 */
class OtherStoresNotification extends Notification
{
    use Queueable;

    /**
     * @param  array<int, string>  $added  Names of the stores that were added.
     * @param  int  $review  Number of stores with a product to review.
     */
    public function __construct(public Product $product, public array $added, public int $review) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        return [
            'product_id' => $this->product->getKey(),
            'added' => $this->added,
            'review' => $this->review,
        ];
    }

    public function toDatabase($notifiable): array
    {
        $lines = array_filter([
            $this->added !== [] ? __('Added: :stores.', ['stores' => implode(', ', $this->added)]) : null,
            $this->review > 0 ? trans_choice(':count store needs your review.|:count stores need your review.', $this->review, ['count' => $this->review]) : null,
        ]);

        return DatabaseNotification::make()
            ->title(__('Search in other stores: :title', ['title' => Str::limit($this->product->title, 60)]))
            // The store names are user input, and the notification body is shown as HTML.
            ->body($lines === [] ? __('Nothing new was found.') : e(implode(' ', $lines)))
            ->status($lines === [] ? 'info' : 'success')
            ->actions(array_filter([
                Action::make('view')
                    ->url(parse_url($this->product->view_url, PHP_URL_PATH))
                    ->label(__('View product')),
                $this->review > 0
                    ? Action::make('review')
                        ->url(parse_url(ListingSuggestionResource::getUrl(), PHP_URL_PATH))
                        ->label(__('Review'))
                    : null,
            ]))
            ->getDatabaseMessage();
    }
}
