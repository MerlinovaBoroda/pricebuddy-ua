<?php

namespace Tests\Feature\Services;

use App\Console\Commands\CreateStores;
use App\Enums\AiFeature;
use App\Enums\CheckFailureReason;
use App\Enums\StockStatus;
use App\Events\PriceCreatedEvent;
use App\Filament\Resources\ProductResource;
use App\Models\Price;
use App\Models\Product;
use App\Models\Store;
use App\Models\Url;
use App\Models\User;
use App\Rules\StoreUrl;
use App\Services\ArchivePrices\ArchiveImportResult;
use App\Services\ArchivePrices\ArchivePriceImporter;
use App\Services\Helpers\IntegrationHelper;
use App\Services\Helpers\SettingsHelper;
use App\Services\Scrapers\Providers\Badseller\BadsellerProvider;
use App\Services\Scrapers\Providers\Badseller\BadsellerScraper;
use App\Services\ScrapeUrl;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Sleep;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/**
 * The fixtures are cut from BADSELLER API answers saved in December 2026.
 */
class RozetkaBadsellerTest extends TestCase
{
    use RefreshDatabase;

    private const string MULTICOOKER = 'https://bt.rozetka.com.ua/ua/philips-na231-00/p498107764/';

    private User $user;

    /** @var array<string, mixed> The answer of the API. */
    private array $answer;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        $this->user = User::factory()->create();
        $this->artisan(CreateStores::COMMAND, ['country' => 'ukraine'])->assertExitCode(0);
        Sleep::fake();
        $this->answer = $this->fixture('product-498107764');
        Http::fake(['https://badseller.net/api/products/498107764' => fn () => Http::response($this->answer)]);
    }

    public function test_the_answer_is_read(): void
    {
        $product = BadsellerScraper::parseProduct($this->answer, '498107764');

        $this->assertSame('Мультипіч Philips Ovi NA231/00', $product['title']);
        $this->assertSame('4999.00', $product['price']);
        $this->assertFalse($product['out_of_stock']);
        $this->assertStringStartsWith('https://content', (string) $product['image']);
        // The history has a newer record than the date of the product.
        $this->assertStringStartsWith('2026-12-09', (string) $product['source_date']);
        $this->assertCount(59, $product['history']);
        $this->assertSame(['date' => '2025-09-29T21:00:00.000000Z', 'price' => 4899.0], $product['history'][0]);
    }

    #[DataProvider('brokenAnswers')]
    public function test_an_answer_with_another_format_gives_no_price(array $change): void
    {
        $this->expectException(RuntimeException::class);

        BadsellerScraper::parseProduct(array_replace_recursive($this->answer, $change), '498107764');
    }

    public static function brokenAnswers(): array
    {
        return [
            'not successful' => [['success' => false]],
            'no product' => [['data' => null]],
            'another product' => [['data' => ['source_id' => 1]]],
            'no price' => [['data' => ['price' => null]]],
            'text as price' => [['data' => ['price' => 'ask']]],
            'no title' => [['data' => ['title' => '']]],
            'unknown stock status' => [['data' => ['sell_status' => 'mystery']]],
        ];
    }

    public function test_a_changed_format_gives_a_clear_message_and_no_price(): void
    {
        $url = $this->track();
        $this->answer = ['result' => ['cost' => 1]];
        $this->travel(1)->days();

        $this->assertNull($url->updatePrice());
        $this->assertTrue($url->refresh()->last_check_failed);
        $this->assertSame(1, $url->prices()->count());

        $errors = ScrapeUrl::providerError(ScrapeUrl::new(self::MULTICOOKER)->scrape());
        $this->assertStringStartsWith('BADSELLER changed the format of its data', (string) $errors);
        // One answer is asked for once, although a failed scrape is repeated.
        Http::assertSentCount(2);
    }

    public function test_a_moved_address_gives_no_price(): void
    {
        Http::fake(['https://badseller.net/api/products/2' => Http::response('', 301, ['Location' => 'https://badseller.net/v2'])]);

        $this->assertStringContainsString('301', $this->validateUrl('https://rozetka.com.ua/ua/x/p2/')[0]);
        Http::assertSentCount(1);
    }

    public function test_requests_name_the_tracker_and_wait_for_each_other(): void
    {
        Http::fake(['https://badseller.net/api/products/1' => Http::response('', 404)]);
        $this->travelTo('2026-12-19 12:00:00');
        $this->track();
        Sleep::assertNeverSlept();

        $this->travel(2)->seconds();
        $this->validateUrl('https://rozetka.com.ua/ua/x/p1/');

        Sleep::assertSequence([Sleep::for(3000)->milliseconds()]);
        Http::assertSent(fn (Request $request): bool => $request->hasHeader('User-Agent', 'PriceBuddy-ua (self-hosted price tracker; Rozetka prices via BADSELLER)'));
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
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://badseller.net/api/products/498107764');
    }

    #[DataProvider('stockStatuses')]
    public function test_stock_is_read(string $status, bool $isAvailable): void
    {
        $this->answer['data']['sell_status'] = $status;

        $this->assertSame($isAvailable ? null : StockStatus::OutOfStock, $this->track()->refresh()->availability);
    }

    public static function stockStatuses(): array
    {
        return [['limited', true], ['out_of_stock', false], ['unavailable', false], ['waiting_for_supply', false]];
    }

    public function test_the_site_is_asked_again_only_after_its_nightly_update(): void
    {
        $this->travelTo(Carbon::parse('2026-12-19 03:00', 'Europe/Kyiv'));
        $url = $this->track();
        $url->updatePrice();
        ScrapeUrl::new(self::MULTICOOKER)->scrape(['use_cache' => false]);
        Http::assertSentCount(1);

        $this->travelTo(Carbon::parse('2026-12-20 01:30', 'Europe/Kyiv'));
        $url->updatePrice();
        Http::assertSentCount(1);

        $this->travelTo(Carbon::parse('2026-12-20 02:01', 'Europe/Kyiv'));
        $url->updatePrice();
        Http::assertSentCount(2);
    }

    public function test_a_product_without_a_page_gets_a_clear_message(): void
    {
        Http::fake(['https://badseller.net/api/products/1' => Http::response('', 404)]);

        $errors = $this->validateUrl('https://rozetka.com.ua/ua/x/p1/');

        $this->assertSame(['BADSELLER does not have this Rozetka product, so its price cannot be tracked. For alcohol, add the link of its card on badseller.net/alcohol instead.'], $errors);
        // One page is asked for once, although a failed scrape is repeated.
        Http::assertSentCount(1);
        $this->assertFalse(Url::createFromUrl('https://rozetka.com.ua/ua/x/p1/', userId: $this->user->id));
    }

    public function test_the_api_says_why_a_product_cannot_be_tracked(): void
    {
        Http::fake(['https://badseller.net/api/products/1' => Http::response('', 404)]);
        Sanctum::actingAs($this->user, ['*']);
        $url = 'https://rozetka.com.ua/ua/x/p1/';
        $message = 'BADSELLER does not have this Rozetka product, so its price cannot be tracked. For alcohol, add the link of its card on badseller.net/alcohol instead.';

        $this->postJson('/api/meta-extraction', ['url' => $url])->assertOk()->assertJsonPath('data.problem', $message);
        $this->postJson('/api/products', ['title' => 'X', 'url' => $url])->assertStatus(422)->assertJsonPath('message', $message);
        $this->assertSame(0, Product::count());

        $this->postJson('/api/meta-extraction', ['url' => self::MULTICOOKER])->assertOk()->assertJsonPath('data.problem', null);
    }

    public function test_the_form_gives_the_same_message_when_ai_repair_is_on(): void
    {
        Http::fake(['https://badseller.net/api/products/1' => Http::response('', 404)]);
        SettingsHelper::setSetting('integrated_services', [
            'scraper_providers' => ['badseller' => ['enabled' => true]],
            'ai' => ['enabled' => true, 'default_provider_id' => 'p1', 'providers' => [['id' => 'p1', 'name' => 'Gemini', 'type' => 'gemini', 'model' => 'm', 'api_key' => 'k']]],
        ]);
        $this->assertTrue(IntegrationHelper::isFeatureEnabled(AiFeature::Healing));

        $this->assertSame(
            ['BADSELLER does not have this Rozetka product, so its price cannot be tracked. For alcohol, add the link of its card on badseller.net/alcohol instead.'],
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

        $this->nextCheck($url, hours: 17);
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

    public function test_a_card_lists_the_lowest_price_of_each_shop(): void
    {
        $card = BadsellerScraper::parseCard($this->fixture('card-3'), '3');
        $shops = collect($card['shops'])->keyBy('name');

        $this->assertSame('Віскі Johnnie Walker Red Label витримка 4 роки 1 л 40%', $card['title']);
        $this->assertSame('759', $card['price']);
        $this->assertFalse($card['out_of_stock']);
        $this->assertCount(10, $shops);
        // Two branches with other prices.
        $this->assertSame(779.0, $shops['Сільпо']['price']);
        $this->assertFalse($shops['Maudau']['in_stock']);
    }

    public function test_a_card_without_stock_has_no_stock_anywhere(): void
    {
        $answer = $this->fixture('card-3');
        foreach ($answer['data']['products'] as &$offers) {
            $offers = array_map(fn (array $offer): array => ['isAvailable' => false] + $offer, $offers);
        }

        $this->assertTrue(BadsellerScraper::parseCard($answer, '3')['out_of_stock']);
        $answer['data']['products'] = [];
        $this->assertNull(BadsellerScraper::parseCard($answer, '3')['price']);
    }

    #[DataProvider('brokenCards')]
    public function test_a_card_with_another_format_gives_no_price(callable $change): void
    {
        $answer = $this->fixture('card-3');
        $change($answer['data']);
        $this->expectException(RuntimeException::class);

        BadsellerScraper::parseCard($answer, '3');
    }

    public static function brokenCards(): array
    {
        return [
            'another card' => [function (array &$data): void {
                $data['productInfo']['id'] = 4;
            }],
            'no shops' => [function (array &$data): void {
                unset($data['shops']);
            }],
            'no offers' => [function (array &$data): void {
                unset($data['products']);
            }],
            'no stock' => [function (array &$data): void {
                unset($data['products']['1'][0]['isAvailable']);
            }],
            'no price' => [function (array &$data): void {
                unset($data['products']['1'][0]['price']);
            }],
        ];
    }

    public function test_an_alcohol_card_is_tracked_for_all_shops_or_for_one(): void
    {
        $answer = $this->fixture('card-3');
        $answer['data']['products']['18'][0]['price'] = 699;
        Http::fake(['https://badseller.net/api/alcohol-product/3' => Http::response($answer)]);

        $any = $this->trackCard();
        $rozetka = $this->trackCard(['values' => ['Rozetka'], 'id' => '1']);
        $maudau = $this->trackCard(['values' => ['Maudau']]);

        $this->assertSame('BADSELLER', $any->store->name);
        $this->assertSame(699.0, (float) $any->latestPrice()->first()->price);
        $this->assertSame(759.0, (float) $rozetka->latestPrice()->first()->price);
        $this->assertNull($rozetka->refresh()->availability);
        $this->assertSame(StockStatus::OutOfStock, $maudau->refresh()->availability);
        // All of them read one answer.
        Http::assertSentCount(1);
    }

    public function test_a_missing_card_gets_its_own_message(): void
    {
        Http::fake(['https://badseller.net/api/alcohol-product/9' => Http::response('', 404)]);

        $this->assertSame(
            ['BADSELLER has no such alcohol card, so its price cannot be tracked.'],
            $this->validateUrl('https://badseller.net/alcohol/9-x'),
        );
    }

    public function test_card_numbers(): void
    {
        $this->assertSame('3', BadsellerProvider::cardNumber('https://badseller.net/alcohol/3-viski?utm=1'));
        $this->assertSame('3', BadsellerProvider::cardNumber('https://www.badseller.net/kyiv/alcohol/3-viski'));
        // The API gives prices for Kyiv only.
        $this->assertNull(BadsellerProvider::cardNumber('https://badseller.net/lviv/alcohol/3-viski'));
        $this->assertNull(BadsellerProvider::cardNumber('https://badseller.net/kyiv/alcohol/discountShop=silpo'));
        $this->assertNull(BadsellerProvider::cardNumber('https://evil.test/alcohol/3-viski'));
    }

    public function test_old_prices_come_from_the_history_without_another_request(): void
    {
        $this->travelTo(Carbon::parse('2026-12-19 12:00', 'Europe/Kyiv'));
        // The product is added during a deep sale, and one old record is wrong.
        $this->answer['data']['price'] = '1500.00';
        $this->answer['data']['prices'][20]['price'] = 99;
        $url = $this->track();
        Event::fake([PriceCreatedEvent::class]);

        $result = app(ArchivePriceImporter::class)->import($url);
        $imported = $url->prices()->whereNotNull('source')->reorder('created_at')->get();

        // Seven records are older than a year.
        $this->assertSame(7, collect($this->answer['data']['prices'])->where('created_at', '<', '2025-12-18T22')->count());
        $this->assertSame(51, $result->saved);
        $this->assertSame(1, $result->rejected);
        $this->assertNull($result->stopReason);
        $this->assertSame([Price::SOURCE_BADSELLER], $imported->pluck('source')->unique()->all());
        // The record of 2026-01-01T22:00Z is the 2nd of January in Kyiv.
        $this->assertSame('2026-01-02', $imported->first()->created_at->setTimezone('Europe/Kyiv')->toDateString());
        $this->assertSame(4899.0, (float) $imported->first()->price);
        Event::assertNotDispatched(PriceCreatedEvent::class);
        Http::assertSentCount(1);

        $this->assertSame(0, app(ArchivePriceImporter::class)->import($url)->saved);
    }

    public function test_an_import_without_an_answer_says_so(): void
    {
        $url = $this->track();
        $this->answer = [];
        $this->travel(1)->days();

        $result = app(ArchivePriceImporter::class)->import($url);

        $this->assertSame(0, $result->saved);
        $this->assertSame(ArchiveImportResult::STOP_BADSELLER, $result->stopReason);
    }

    public function test_an_alcohol_card_has_no_old_prices(): void
    {
        Http::fake(['https://badseller.net/api/alcohol-product/3' => Http::response($this->fixture('card-3'))]);
        $result = app(ArchivePriceImporter::class)->import($this->trackCard());

        $this->assertSame(0, $result->saved);
        $this->assertNull($result->stopReason);
        Http::assertSentCount(1);
    }

    /**
     * @param  array<string, mixed>|null  $variant
     */
    private function trackCard(?array $variant = null): Url
    {
        $product = Product::factory()->create(['user_id' => $this->user->id]);
        $url = Url::createFromUrl('https://badseller.net/alcohol/3-viski', $product->id, $this->user->id, variant: $variant);
        $this->assertInstanceOf(Url::class, $url);

        return $url;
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
        $this->answer['data']['price'] = $price;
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

    /**
     * @return array<string, mixed>
     */
    private function fixture(string $name): array
    {
        return json_decode((string) file_get_contents(base_path("tests/Fixtures/Ukraine/badseller-$name.json")), true);
    }
}
