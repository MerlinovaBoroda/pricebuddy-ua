<?php

namespace App\Models;

use App\Enums\SuggestionReason;
use App\Enums\SuggestionStatus;
use App\Jobs\AddUrlToProductJob;
use App\Services\Helpers\CurrencyHelper;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A page in another store that can be the tracked product.
 *
 * @property int $id
 * @property int $product_id
 * @property int $store_id
 * @property string $url
 * @property string $url_normalized
 * @property string $title
 * @property float|null $price
 * @property string|null $currency
 * @property SuggestionStatus $status
 * @property SuggestionReason|null $reason
 * @property Product|null $product
 * @property Store|null $store
 */
class ListingSuggestion extends Model
{
    protected $guarded = [];

    protected $casts = [
        'price' => 'float',
        'status' => SuggestionStatus::class,
        'reason' => SuggestionReason::class,
    ];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function scopePending(Builder $query): Builder
    {
        return $query->where('status', SuggestionStatus::Pending);
    }

    /**
     * Only suggestions for the products of a user.
     */
    public function scopeForUser(Builder $query, ?int $userId): Builder
    {
        return $query->whereHas('product', fn (Builder $product): Builder => $product->where('user_id', $userId));
    }

    public function priceFormatted(): ?string
    {
        return $this->price === null ? null : CurrencyHelper::toString($this->price, iso: $this->currency);
    }

    /**
     * Track this page. The listing is added in the background, because the page is read again.
     */
    public function accept(): void
    {
        if ($this->status !== SuggestionStatus::Pending || ! $this->product) {
            return;
        }

        $this->update(['status' => SuggestionStatus::Accepted]);

        AddUrlToProductJob::dispatch($this->product_id, $this->url, $this->product->user_id);
    }

    public function reject(): void
    {
        if ($this->status === SuggestionStatus::Pending) {
            $this->update(['status' => SuggestionStatus::Rejected]);
        }
    }
}
