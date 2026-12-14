<?php

namespace App\Filament\Resources\ListingSuggestionResource\Pages;

use App\Filament\Resources\ListingSuggestionResource;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\Support\Htmlable;

class ListListingSuggestions extends ListRecords
{
    protected static string $resource = ListingSuggestionResource::class;

    public function getSubheading(): string|Htmlable|null
    {
        return __('Pages in other stores that can be your products. A page is tracked only after you add it.');
    }
}
