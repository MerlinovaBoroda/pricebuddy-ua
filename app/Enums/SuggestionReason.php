<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * Why a product found in another store needs a review.
 */
enum SuggestionReason: string implements HasLabel
{
    case Name = 'name';

    case Price = 'price';

    public function getLabel(): string
    {
        return match ($this) {
            self::Name => __('The name is similar, not the same'),
            self::Price => __('The price is very different'),
        };
    }
}
