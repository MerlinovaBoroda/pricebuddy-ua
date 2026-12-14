<?php

namespace Tests\Feature;

use App\Enums\Statuses;
use App\Enums\StockStatus;
use App\Filament\Resources\LogMessageResource;
use App\Filament\Resources\ProductResource;
use App\Filament\Resources\ProductSourceResource;
use App\Filament\Resources\StoreResource;
use App\Models\Product;
use App\Models\Store;
use App\Models\Url;
use App\Models\User;
use App\Notifications\AddUrlFailedNotification;
use App\Notifications\PriceAlertNotification;
use App\Notifications\ScrapeFailNotification;
use App\Notifications\StockAlertNotification;
use App\Services\Helpers\LocaleHelper;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class UkrainianTranslationTest extends TestCase
{
    use RefreshDatabase;

    public function test_app_strings_are_translated(): void
    {
        $this->assertSame('Зберегти', __('Save', [], 'uk'));
    }

    /**
     * Ukrainian has three plural forms: 1, 21, 31 / 2-4, 22-24 / 0, 5-20, 25-30.
     */
    #[DataProvider('pluralProvider')]
    public function test_plural_strings_use_the_ukrainian_plural_forms(int $count, string $expected): void
    {
        $this->assertSame($expected, trans_choice(':count listing|:count listings', $count, [], 'uk'));
    }

    public static function pluralProvider(): array
    {
        return [
            [0, '0 пропозицій'],
            [1, '1 пропозиція'],
            [2, '2 пропозиції'],
            [4, '4 пропозиції'],
            [5, '5 пропозицій'],
            [11, '11 пропозицій'],
            [12, '12 пропозицій'],
            [21, '21 пропозиція'],
            [22, '22 пропозиції'],
            [112, '112 пропозицій'],
        ];
    }

    public function test_every_string_is_translated(): void
    {
        $italian = $this->strings('it');
        $ukrainian = $this->strings('uk');

        $this->assertSame([], array_values(array_diff(array_keys($italian), array_keys($ukrainian))));
        $this->assertSame([], array_keys(array_filter($ukrainian, fn (string $text): bool => trim($text) === '')));
    }

    /**
     * A lost placeholder hides a value, and a changed one shows its raw name.
     */
    public function test_every_string_keeps_its_placeholders(): void
    {
        $placeholders = function (string $text): array {
            preg_match_all('/:[a-z_]+/', $text, $matches);

            return collect($matches[0])->unique()->sort()->values()->all();
        };

        // The unit follows the placeholder at once, as in "2d". See test_next_check_label_is_translated().
        $countdown = [':daysd', ':hoursh', ':minutesm', ':secondss'];

        foreach (Arr::except($this->strings('uk'), $countdown) as $key => $text) {
            foreach ($this->isPlural($key) ? explode('|', $text) : [$text] as $form) {
                $this->assertSame($placeholders($this->isPlural($key) ? explode('|', $key)[1] : $key), $placeholders($form), $key);
            }
        }
    }

    public function test_every_plural_string_has_three_forms(): void
    {
        foreach ($this->strings('uk') as $key => $text) {
            if ($this->isPlural($key)) {
                $this->assertCount(3, explode('|', $text), $key);
            }
        }
    }

    public function test_filament_strings_use_the_bundled_ukrainian_translation(): void
    {
        $this->assertSame('Інфопанель', __('filament-panels::pages/dashboard.title', [], 'uk'));
        $this->assertStringContainsString('не існує', __('filament-panels::pages/auth/password-reset/request-password-reset.notifications.sent.body', [], 'uk'));
    }

    public function test_resource_labels_are_translated(): void
    {
        app()->setLocale('uk');

        $this->assertSame('товар', ProductResource::getModelLabel());
        $this->assertSame('товари', ProductResource::getPluralModelLabel());
        $this->assertSame('Товари', ProductResource::getNavigationLabel());
        $this->assertSame('Записи журналу', LogMessageResource::getNavigationLabel());
        $this->assertSame('Джерела товарів', ProductSourceResource::getNavigationLabel());
        $this->assertSame('Зчитування', StoreResource::getNavigationGroup());
    }

    public function test_enum_labels_are_translated(): void
    {
        app()->setLocale('uk');

        $this->assertSame('Немає в наявності', StockStatus::OutOfStock->getLabel());
        $this->assertSame('Опубліковано', Statuses::Published->getLabel());
    }

    public function test_validation_messages_are_translated(): void
    {
        app()->setLocale('uk');

        $errors = Validator::make(['link' => 'x', 'name' => ''], ['link' => 'url', 'name' => 'required'], attributes: ['link' => 'URL', 'name' => 'назва'])->errors();

        $this->assertSame('Поле «URL» має містити правильний URL.', $errors->first('link'));
        $this->assertSame('Поле «назва» обов’язкове.', $errors->first('name'));
    }

    public function test_every_validation_message_is_translated(): void
    {
        foreach (['auth', 'pagination', 'passwords', 'validation'] as $file) {
            $english = array_filter(trans($file, [], 'en'), fn (string $key): bool => ! in_array($key, ['custom', 'attributes'], true), ARRAY_FILTER_USE_KEY);
            $ukrainian = require lang_path("uk/$file.php");

            $this->assertSame([], array_values(array_diff(array_keys(array_filter(Arr::dot($english))), array_keys(Arr::dot($ukrainian)))), $file);
        }
    }

    public function test_price_alerts_are_translated(): void
    {
        app()->setLocale('uk');
        $url = $this->urlWithPrice(80);

        $drop = (new PriceAlertNotification($url, 100))->toArray(new User);
        $this->assertStringStartsWith('Ціна знизилася: Навушники (', $drop['title']);
        $this->assertStringStartsWith('Ціна знизилася в Rozetka: Навушники — ', $drop['summary']);
        $this->assertStringContainsString('(було ', $drop['summary']);

        $this->assertStringStartsWith('Ціна зросла: Навушники (', (new PriceAlertNotification($url, 50))->toArray(new User)['title']);
        $this->assertStringStartsWith('Тест: Ціна знизилася: ', (new PriceAlertNotification($url))->asTest()->toArray(new User)['title']);

        $actions = collect((new PriceAlertNotification($url))->toDatabase(new User)['actions'])->pluck('label')->all();
        $this->assertSame(['Переглянути товар', 'Купити'], $actions);
    }

    public function test_stock_alerts_are_translated(): void
    {
        app()->setLocale('uk');
        $data = (new StockAlertNotification($this->urlWithPrice(80)))->toArray(new User);

        $this->assertSame('Знову в наявності: Навушники', $data['title']);
        $this->assertSame('У магазині Rozetka знову є в наявності: Навушники', $data['summary']);
    }

    public function test_failure_notifications_are_translated(): void
    {
        app()->setLocale('uk');
        $product = $this->urlWithPrice(80)->product;

        $failed = (new AddUrlFailedNotification($product, 'https://example.com/a'))->toDatabase(new User);
        $this->assertSame('Не вдалося додати URL до Навушники', $failed['title']);
        $this->assertSame('https://example.com/a не має ціни, або жоден магазин не підходить.', $failed['body']);

        $this->assertSame('Помилка зчитування URL товару', (new ScrapeFailNotification($product))->toDatabase(new User)['title']);
    }

    public function test_next_check_label_is_translated(): void
    {
        app()->setLocale('uk');
        $product = Product::factory()->create(['refresh_interval' => 3600]);

        foreach (['1 год' => 60, '2 дн' => 48 * 60, '<1 год' => 20] as $label => $minutes) {
            $product->forceFill(['next_check_at' => now()->addMinutes($minutes)])->saveQuietly();

            $this->assertSame($label, $product->nextCheckShortLabel());
        }
    }

    public function test_locale_and_currency_names_are_translated(): void
    {
        app()->setLocale('uk');

        $this->assertSame('uk_UA (українська)', LocaleHelper::getAllLocalesAsOptions()['uk_UA']);
        $this->assertSame('UAH (українська гривня)', LocaleHelper::getAllCurrencyLocalesAsOptions()['UAH']);
    }

    private function urlWithPrice(float $price): Url
    {
        $url = Url::factory()->create([
            'store_id' => Store::factory()->create(['name' => 'Rozetka'])->getKey(),
            'product_id' => Product::factory()->create(['title' => 'Навушники'])->getKey(),
        ]);
        $url->prices()->create(['price' => $price, 'store_id' => $url->store_id]);

        return $url->refresh();
    }

    private function isPlural(string $key): bool
    {
        return str_contains($key, ':count') && substr_count($key, '|') === 1;
    }

    /**
     * @return array<string, string>
     */
    private function strings(string $locale): array
    {
        return json_decode((string) file_get_contents(lang_path("$locale.json")), true);
    }
}
