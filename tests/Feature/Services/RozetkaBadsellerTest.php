<?php

namespace Tests\Feature\Services;

use App\Console\Commands\CreateStores;
use App\Enums\AiFeature;
use App\Enums\CheckFailureReason;
use App\Enums\StockStatus;
use App\Filament\Resources\ProductResource;
use App\Models\Product;
use App\Models\Store;
use App\Models\Url;
use App\Models\User;
use App\Rules\StoreUrl;
use App\Services\Helpers\IntegrationHelper;
use App\Services\Helpers\SettingsHelper;
use App\Services\Scrapers\Providers\Badseller\BadsellerProvider;
use App\Services\Scrapers\Providers\Badseller\BadsellerScraper;
use App\Services\ScrapeUrl;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/**
 * The fixtures are cut from BADSELLER pages saved in December 2026.
 */
class RozetkaBadsellerTest extends TestCase
{
    use RefreshDatabase;

    private const string MULTICOOKER = 'https://bt.rozetka.com.ua/ua/philips-na231-00/p498107764/';

    private User $user;

    private string $page;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        $this->user = User::factory()->create();
        $this->artisan(CreateStores::COMMAND, ['country' => 'ukraine'])->assertExitCode(0);
        $this->page = $this->fixture('498107764');
        Http::fake(['https://badseller.net/products/498107764' => fn () => Http::response($this->page)]);
    }

    #[DataProvider('pages')]
    public function test_the_page_is_read(string $number, string $title, string $price, string $date): void
    {
        $product = BadsellerScraper::parse($this->fixture($number), $number);

        $this->assertStringStartsWith($title, $product['title']);
        $this->assertSame($price, $product['price']);
        $this->assertFalse($product['out_of_stock']);
        $this->assertStringStartsWith('https://content', (string) $product['image']);
        $this->assertStringStartsWith($date, (string) $product['source_date']);
    }

    public static function pages(): array
    {
        return [
            'monitor' => ['531503654', 'Монітор 27" ASUS TUF Gaming VG27AQL5A', '10799.00', '2026-12-12'],
            // Its history has a newer record than the date of the product.
            'multicooker' => ['498107764', 'Мультипіч Philips Ovi NA231/00', '4999.00', '2026-12-09'],
            'phone' => ['620419886', 'Мобільний телефон Apple iPhone 18 Pro Max 256GB Burgundy', '84999.00', '2026-12-08'],
        ];
    }

    #[DataProvider('brokenPages')]
    public function test_a_page_with_another_format_gives_no_price(callable $change): void
    {
        $this->expectException(RuntimeException::class);

        BadsellerScraper::parse($change($this->fixture('498107764')), '498107764');
    }

    public static function brokenPages(): array
    {
        return [
            'no script' => [fn (string $page): string => str_replace('__NUXT__', '__OTHER__', $page)],
            'another product' => [fn (string $page): string => str_replace('source_id:498107764', 'source_id:1', $page)],
            'no price' => [fn (string $page): string => str_replace('price:"4999.00"', 'price:null', $page)],
            'an expression as price' => [fn (string $page): string => str_replace('price:"4999.00"', 'price:a+b', $page)],
            'unknown name' => [fn (string $page): string => str_replace('price:"4999.00"', 'price:zzz', $page)],
            'unknown stock status' => [fn (string $page): string => str_replace('sell_status:a', 'sell_status:"mystery"', $page)],
            'missing argument' => [fn (string $page): string => str_replace('}("available",', '}(', $page)],
            'block page' => [fn (string $page): string => '<html><title>Just a moment...</title></html>'],
        ];
    }

    public function test_a_rozetka_link_is_tracked_without_a_request_to_rozetka(): void
    {
        $url = $this->track();

        $this->assertSame('Rozetka', $url->store->name);
        $this->assertSame(self::MULTICOOKER, $url->url);
        $this->assertSame(4999.0, (float) $url->latestPrice()->first()->price);
        $this->assertNull($url->availability);
        $this->assertSame('2026-12-09', $url->refresh()->source_updated_at->toDateString());
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://badseller.net/products/498107764');
    }

    #[DataProvider('stockStatuses')]
    public function test_stock_is_read(string $status, bool $isAvailable): void
    {
        $this->page = str_replace('sell_status:a', 'sell_status:"'.$status.'"', $this->page);

        $this->assertSame($isAvailable ? null : StockStatus::OutOfStock, $this->track()->refresh()->availability);
    }

    public static function stockStatuses(): array
    {
        return [['limited', true], ['out_of_stock', false], ['unavailable', false], ['waiting_for_supply', false]];
    }

    public function test_repeated_checks_read_the_page_once(): void
    {
        $url = $this->track();
        $url->updatePrice();
        ScrapeUrl::new(self::MULTICOOKER)->scrape(['use_cache' => false]);
        Http::assertSentCount(1);

        $this->travel(7)->hours();
        $url->updatePrice();
        Http::assertSentCount(2);
    }

    public function test_a_product_without_a_page_gets_a_clear_message(): void
    {
        Http::fake(['https://badseller.net/products/1' => Http::response('', 404)]);

        $errors = $this->validateUrl('https://rozetka.com.ua/ua/x/p1/');

        $this->assertSame(['BADSELLER has no page for this Rozetka product, so its price cannot be tracked.'], $errors);
        // One page is asked for once, although a failed scrape is repeated.
        Http::assertSentCount(1);
        $this->assertFalse(Url::createFromUrl('https://rozetka.com.ua/ua/x/p1/', userId: $this->user->id));
    }

    public function test_the_api_says_why_a_product_cannot_be_tracked(): void
    {
        Http::fake(['https://badseller.net/products/1' => Http::response('', 404)]);
        Sanctum::actingAs($this->user, ['*']);
        $url = 'https://rozetka.com.ua/ua/x/p1/';
        $message = 'BADSELLER has no page for this Rozetka product, so its price cannot be tracked.';

        $this->postJson('/api/meta-extraction', ['url' => $url])->assertOk()->assertJsonPath('data.problem', $message);
        $this->postJson('/api/products', ['title' => 'X', 'url' => $url])->assertStatus(422)->assertJsonPath('message', $message);
        $this->assertSame(0, Product::count());

        $this->postJson('/api/meta-extraction', ['url' => self::MULTICOOKER])->assertOk()->assertJsonPath('data.problem', null);
    }

    public function test_the_form_gives_the_same_message_when_ai_repair_is_on(): void
    {
        Http::fake(['https://badseller.net/products/1' => Http::response('', 404)]);
        SettingsHelper::setSetting('integrated_services', [
            'scraper_providers' => ['badseller' => ['enabled' => true]],
            'ai' => ['enabled' => true, 'default_provider_id' => 'p1', 'providers' => [['id' => 'p1', 'name' => 'Gemini', 'type' => 'gemini', 'model' => 'm', 'api_key' => 'k']]],
        ]);
        $this->assertTrue(IntegrationHelper::isFeatureEnabled(AiFeature::Healing));

        $this->assertSame(
            ['BADSELLER has no page for this Rozetka product, so its price cannot be tracked.'],
            $this->validateUrl('https://rozetka.com.ua/ua/x/p1/'),
        );
    }

    public function test_a_link_without_a_product_number_gets_a_clear_message(): void
    {
        $this->assertStringContainsString('/p620419886/', $this->validateUrl('https://rozetka.com.ua/ua/mobile-phones/c80003/')[0]);
        Http::assertNothingSent();
    }

    public function test_product_numbers(): void
    {
        $this->assertSame('620419886', BadsellerProvider::productNumber('https://rozetka.com.ua/ua/apple/p620419886/?gclid=1'));
        $this->assertSame('531503654', BadsellerProvider::productNumber('https://hard.rozetka.com.ua/ua/asus/p531503654/comments/'));
        $this->assertNull(BadsellerProvider::productNumber('https://notrozetka.com.ua/ua/apple/p620419886/'));
        $this->assertNull(BadsellerProvider::productNumber('https://rozetka.com.ua.evil.test/p620419886/'));
    }

    public function test_only_listed_domains_share_a_store_with_their_subdomains(): void
    {
        $rozetka = Store::where('slug', 'rozetka')->sole();

        $this->assertTrue($rozetka->is(Store::query()->domainFilter('hard.rozetka.com.ua')->sole()));
        $this->assertTrue($rozetka->hasDomain('hard.rozetka.com.ua'));
        // Sellers on Prom have their own subdomains.
        $this->assertFalse(Store::query()->domainFilter('seller.prom.ua')->exists());
    }

    public function test_a_very_low_price_waits_for_a_second_check(): void
    {
        $url = $this->track();
        $this->price('999.00');

        $this->nextCheck($url, hours: 7);
        $this->assertSame(4999.0, (float) $url->latestPrice()->first()->price);
        $this->assertSame(CheckFailureReason::PriceUnconfirmed, $url->last_check_reason);
        $this->assertFalse($url->last_check_failed);
        $this->assertStringContainsString('999', (string) $url->sourceNote());

        // Still too early.
        $this->nextCheck($url, hours: 7);
        $this->assertSame(4999.0, (float) $url->latestPrice()->first()->price);

        $this->nextCheck($url, hours: 14);
        $this->assertSame(999.0, (float) $url->latestPrice()->first()->price);
        $this->assertNull($url->held_price);
        $this->assertNull($url->last_check_reason);
    }

    public function test_a_wrong_low_price_is_never_saved(): void
    {
        $url = $this->track();
        $this->price('999.00');
        $this->nextCheck($url, hours: 24);
        $this->price('4799.00');
        $this->nextCheck($url, hours: 24);

        $this->assertSame([4999.0, 4799.0], $url->prices()->reorder('id')->pluck('price')->map(fn ($price): float => (float) $price)->all());
        $this->assertNull($url->held_price);
    }

    public function test_an_ordinary_discount_is_saved_at_once(): void
    {
        $url = $this->track();
        $this->price('2499.00');
        $this->nextCheck($url, hours: 24);

        $this->assertSame(2499.0, (float) $url->latestPrice()->first()->price);
    }

    public function test_other_stores_save_a_very_low_price_at_once(): void
    {
        $url = Url::factory()->create();
        $url->updatePrice(1000);
        $url->updatePrice(100);

        $this->assertSame(100.0, (float) $url->latestPrice()->first()->price);
        $this->assertNull($url->sourceNote());
    }

    public function test_the_product_page_shows_the_date_of_the_price(): void
    {
        $this->travelTo('2026-12-14');
        $url = $this->track();
        $this->actingAs($this->user);
        $page = ProductResource::getUrl('view', ['record' => $url->product]);

        $this->get($page)->assertOk()->assertSee('Last change recorded 9 Dec 2026');

        $this->travelTo('2027-01-20');
        $this->get($page)->assertSee('No change recorded since 9 Dec 2026. Check the price in the store.');
    }

    private function track(): Url
    {
        $product = Product::factory()->create(['user_id' => $this->user->id]);
        $url = Url::createFromUrl(self::MULTICOOKER, $product->id, $this->user->id);
        $this->assertInstanceOf(Url::class, $url);

        return $url;
    }

    private function price(string $price): void
    {
        $this->page = (string) preg_replace('/,price:"[\d.]+"/', ',price:"'.$price.'"', $this->page);
    }

    private function nextCheck(Url $url, int $hours): void
    {
        $this->travel($hours)->hours();
        Cache::flush();
        $this->assertNotNull($url->refresh()->updatePrice());
        $url->refresh();
    }

    /**
     * @return array<int, string>
     */
    private function validateUrl(string $url): array
    {
        return Validator::make(['url' => $url], ['url' => [new StoreUrl]])->errors()->get('url');
    }

    private function fixture(string $number): string
    {
        return (string) file_get_contents(base_path("tests/Fixtures/Ukraine/rozetka-badseller-$number.html"));
    }
}
