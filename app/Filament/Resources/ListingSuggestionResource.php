<?php

namespace App\Filament\Resources;

use App\Enums\SuggestionReason;
use App\Filament\Resources\ListingSuggestionResource\Pages;
use App\Filament\Traits\HasTranslatedLabels;
use App\Models\ListingSuggestion;
use App\Models\Product;
use App\Providers\Filament\AdminPanelProvider;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Columns\Layout\Split;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * Products found in other stores that wait for a yes or no from the user.
 */
class ListingSuggestionResource extends Resource
{
    use HasTranslatedLabels;

    protected static ?string $model = ListingSuggestion::class;

    protected static ?string $navigationIcon = 'heroicon-o-building-storefront';

    protected static ?string $navigationLabel = 'To review';

    protected static ?string $modelLabel = 'Suggestion';

    protected static ?string $pluralModelLabel = 'Found in other stores';

    protected static ?int $navigationSort = 15;

    public static function getEloquentQuery(): Builder
    {
        return ListingSuggestion::query()
            ->forUser(auth()->id())
            ->pending()
            ->with(['product', 'store']);
    }

    public static function getNavigationBadge(): ?string
    {
        $count = self::getEloquentQuery()->count();

        return $count > 0 ? (string) $count : null;
    }

    public static function canCreate(): bool
    {
        return false;
    }

    /**
     * The review list with the suggestions for one product.
     */
    public static function urlForProduct(Product $product): string
    {
        return self::getUrl(parameters: ['tableFilters' => ['product' => ['value' => $product->getKey()]]]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                // One card per page on a phone, so the buttons stay on the screen.
                Split::make([
                    TextColumn::make('title')
                        ->label(__('Found'))
                        ->weight('medium')
                        ->wrap()
                        ->searchable()
                        ->description(fn (ListingSuggestion $record): string => __('Your product: :title', ['title' => $record->product?->title])),
                    TextColumn::make('store.name')
                        ->label(__('Store'))
                        ->grow(false),
                    TextColumn::make('price')
                        ->label(__('Price'))
                        ->formatStateUsing(fn (ListingSuggestion $record): ?string => $record->priceFormatted())
                        ->placeholder(__('Unavailable'))
                        ->weight('bold')
                        ->grow(false),
                    TextColumn::make('reason')
                        ->label(__('Why review'))
                        ->wrap()
                        ->color('gray')
                        ->formatStateUsing(fn (SuggestionReason $state): string => $state->getLabel()),
                ])->from('md'),
            ])
            ->filters([
                SelectFilter::make('product')
                    ->label(__('Product'))
                    ->options(fn (): array => Product::query()
                        ->where('user_id', auth()->id())
                        ->whereIn('id', self::getEloquentQuery()->select('product_id'))
                        ->pluck('title', 'id')
                        ->all())
                    ->query(fn (Builder $query, array $data): Builder => $query->when($data['value'] ?? null, fn (Builder $query, $id): Builder => $query->where('product_id', $id))),
            ])
            ->actions([
                Tables\Actions\Action::make('open')
                    ->label(__('Open'))
                    ->icon('heroicon-m-arrow-top-right-on-square')
                    ->color('gray')
                    ->url(fn (ListingSuggestion $record): string => $record->url, shouldOpenInNewTab: true),
                Tables\Actions\Action::make('accept')
                    ->label(__('Same product'))
                    ->icon('heroicon-m-check')
                    ->action(function (ListingSuggestion $record): void {
                        $record->accept();
                        self::notifyAccepted();
                    }),
                Tables\Actions\Action::make('reject')
                    ->label(__('Not the same'))
                    ->icon('heroicon-m-x-mark')
                    ->color('gray')
                    ->action(fn (ListingSuggestion $record) => $record->reject()),
            ])
            ->bulkActions([
                Tables\Actions\BulkAction::make('accept_selected')
                    ->label(__('Same product'))
                    ->icon('heroicon-m-check')
                    ->deselectRecordsAfterCompletion()
                    ->action(function (Collection $records): void {
                        /** @var Collection<int, ListingSuggestion> $records */
                        $records->each(fn (ListingSuggestion $record) => $record->accept());
                        self::notifyAccepted();
                    }),
                Tables\Actions\BulkAction::make('reject_selected')
                    ->label(__('Not the same'))
                    ->icon('heroicon-m-x-mark')
                    ->color('gray')
                    ->deselectRecordsAfterCompletion()
                    ->action(function (Collection $records): void {
                        /** @var Collection<int, ListingSuggestion> $records */
                        $records->each(fn (ListingSuggestion $record) => $record->reject());
                    }),
            ])
            ->defaultSort('id', 'desc')
            ->paginated(AdminPanelProvider::DEFAULT_PAGINATION)
            ->emptyStateHeading(__('Nothing to review'))
            ->emptyStateDescription(__('Open a product and use "Find stores".'))
            ->emptyStateIcon('heroicon-o-building-storefront');
    }

    protected static function notifyAccepted(): void
    {
        Notification::make()
            ->title(__('The store is being added in the background'))
            ->success()
            ->send();
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListListingSuggestions::route('/'),
        ];
    }
}
