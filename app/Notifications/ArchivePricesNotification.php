<?php

namespace App\Notifications;

use App\Models\Product;
use App\Services\ArchivePrices\ArchiveImportResult;
use Filament\Notifications\Actions\Action;
use Filament\Notifications\Notification as DatabaseNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;

/**
 * The result of one import of old prices.
 */
class ArchivePricesNotification extends Notification
{
    use Queueable;

    public function __construct(public Product $product, public ArchiveImportResult $result) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        return ['product_id' => $this->product->getKey()] + $this->result->toArray();
    }

    public function toDatabase($notifiable): array
    {
        $result = $this->result;

        $lines = array_filter([
            $result->saved > 0
                ? trans_choice('Imported :count old price.|Imported :count old prices.', $result->saved, ['count' => $result->saved])
                : __('No old prices were found.'),
            $result->rejected > 0
                ? trans_choice(':count price was skipped as far from the usual price.|:count prices were skipped as far from the usual price.', $result->rejected, ['count' => $result->rejected])
                : null,
            $result->skippedListings > 0
                ? trans_choice(':count listing has no price check yet, so it was skipped.|:count listings have no price check yet, so they were skipped.', $result->skippedListings, ['count' => $result->skippedListings])
                : null,
            match ($result->stopReason) {
                ArchiveImportResult::STOP_RATE_LIMITED => __('The Internet Archive asked to slow down, so the import stopped. Try again later.'),
                ArchiveImportResult::STOP_UNREACHABLE => __('The Internet Archive did not answer, so the import stopped. Try again later.'),
                ArchiveImportResult::STOP_BADSELLER => __('BADSELLER did not give its price history. Try again later.'),
                default => null,
            },
        ]);

        return DatabaseNotification::make()
            ->title(__('Old prices: :title', ['title' => Str::limit($this->product->title, 60)]))
            ->body(e(implode(' ', $lines)))
            ->status($result->stopReason !== null ? 'warning' : ($result->saved > 0 ? 'success' : 'info'))
            ->actions([
                Action::make('view')
                    ->url(parse_url($this->product->view_url, PHP_URL_PATH))
                    ->label(__('View product')),
            ])
            ->getDatabaseMessage();
    }
}
