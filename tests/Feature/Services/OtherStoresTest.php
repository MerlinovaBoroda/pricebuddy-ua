<?php

namespace Tests\Feature\Services;

use App\Console\Commands\FindInOtherStores;
use App\Enums\SuggestionReason;
use App\Enums\SuggestionStatus;
use App\Filament\Resources\ListingSuggestionResource;
use App\Filament\Resources\ListingSuggestionResource\Pages\ListListingSuggestions;
use App\Filament\Resources\ProductResource\Pages\ViewProduct;
use App\Jobs\AddUrlToProductJob;
use App\Jobs\FindInOtherStoresJob;
use App\Models\ListingSuggestion;
use App\Models\Product;
use App\Models\Store;
use App\Models\Url;
use App\Models\User;
use App\Notifications\OtherStoresNotification;
use App\Services\Helpers\SettingsHelper;
use App\Services\OtherStores\OtherStoreFinder;
use App\Services\OtherStores\ProductLists;
use App\Services\OtherStores\ProductName;
use App\Settings\AppSettings;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

class OtherStoresTest extends TestCase
{
    use RefreshDatabase;

    private const string NAME = 'Смартфон Samsung Galaxy A37 8/256GB Black (SM-A376BZAGEUC)';

    private const string LINK = 'https://ktc.ua/goods/smartfon-samsung-galaxy-a37-8-256gb-black-sm-a376bzageuc.html';

    private const string SIMILAR = 'https://ktc.ua/goods/smartfon-samsung-galaxy-a37-8-256gb.html';

    private User $user;

    private Store $store;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        Sleep::fake();
        Http::preventStrayRequests();
        $this->app->useStoragePath(sys_get_temp_dir().'/other-stores-'.getmypid());
        File::ensureDirectoryExists(storage_path('framework/views'));

        $this->user = User::factory()->create();
        $this->store = $this->store('KTC', 'ktc.ua');
        $this->product = Product::factory()->create(['title' => self::NAME, 'user_id' => $this->user->id]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory(storage_path());

        parent::tearDown();
    }

    public function test_the_same_product_is_added_at_once(): void
    {
        $this->trackedPrice(16000);
        $this->fakeList([self::LINK => ['Samsung Galaxy A37 5G 8/256Gb чорний (SM-A376BZAGEUC)', 15500]]);

        $this->assertSame(SuggestionStatus::Added, $this->find());

        $url = $this->product->urls()->where('store_id', $this->store->id)->sole();
        $this->assertSame(self::LINK, $url->url);
        $this->assertSame(15500.0, (float) $url->latestPrice()->first()->price);
    }

    public function test_a_similar_name_waits_for_review(): void
    {
        $this->trackedPrice(16000);
        $this->fakeList([self::SIMILAR => ['Samsung Galaxy A37 8/256GB', 15500]]);

        $this->assertSame(SuggestionStatus::Pending, $this->find());

        $this->assertSame(0, $this->product->urls()->where('store_id', $this->store->id)->count());
        $this->assertSame(SuggestionReason::Name, ListingSuggestion::sole()->reason);
    }

    public function test_the_same_name_with_a_very_different_price_waits_for_review(): void
    {
        $this->trackedPrice(16000);
        $this->fakeList([self::LINK => [self::NAME, 700]]);

        $this->assertSame(SuggestionStatus::Pending, $this->find());
        $this->assertSame(SuggestionReason::Price, ListingSuggestion::sole()->reason);
    }

    public function test_a_similar_name_with_a_very_different_price_is_ignored(): void
    {
        $this->trackedPrice(16000);
        $this->fakeList([self::SIMILAR => ['Samsung Galaxy A37 Ringke', 300]]);

        $this->assertNull($this->find());
        $this->assertSame(SuggestionStatus::Ignored, ListingSuggestion::sole()->status);
    }

    public function test_another_product_is_not_suggested_and_not_fetched_again(): void
    {
        $this->fakeList([self::SIMILAR => ['Samsung Galaxy A37 8/128GB Blue', 15500]]);

        $this->assertNull($this->find());
        $this->assertSame(SuggestionStatus::Ignored, ListingSuggestion::sole()->status);

        $this->find();
        Http::assertSentCount(3);
    }

    public function test_a_rejected_page_is_not_suggested_again(): void
    {
        $this->fakeList([self::SIMILAR => ['Samsung Galaxy A37 8/256GB', 15500]]);
        $this->find();
        ListingSuggestion::sole()->reject();

        $this->assertNull($this->find());
        $this->assertSame(SuggestionStatus::Rejected, ListingSuggestion::sole()->status);
    }

    public function test_a_store_that_is_already_tracked_is_not_searched(): void
    {
        Url::factory()->create(['product_id' => $this->product->id, 'store_id' => $this->store->id, 'url' => 'https://ktc.ua/goods/x']);

        $this->assertNull($this->find());
        $this->assertSame([], OtherStoreFinder::new()->storeIds($this->product));
    }

    public function test_links_to_accessories_and_other_models_are_skipped(): void
    {
        $this->fakeList([
            'https://ktc.ua/goods/chohol-samsung-galaxy-a37-black.html' => ['x', 1],
            'https://ktc.ua/goods/samsung-galaxy-a37-pro-256gb.html' => ['x', 1],
            'https://ktc.ua/goods/samsung-galaxy-a37-8128gb-black.html' => ['x', 1],
            'https://ktc.ua/goods/samsung-galaxy-a37-8256gb-white.html' => ['x', 1],
            self::SIMILAR => ['x', 1],
            self::LINK => ['x', 1],
        ]);
        $lists = ProductLists::new();

        $this->assertSame(6, $lists->refresh('ktc.ua'));
        $this->assertSame([self::LINK, self::SIMILAR], $lists->find('ktc.ua', new ProductName(self::NAME)));
        $this->assertTrue($lists->isFresh('ktc.ua'));
        // Specifications after a slash are not in links.
        $this->assertSame([self::LINK, self::SIMILAR], $lists->find('ktc.ua', new ProductName('Samsung Galaxy A37 256GB Black / 5000 mAh')));
    }

    public function test_the_old_list_stays_when_the_download_fails(): void
    {
        $this->fakeList([self::LINK => ['x', 1]]);
        $lists = ProductLists::new();
        $lists->refresh('ktc.ua');

        Http::swap(new Factory);
        Http::fake(['*' => Http::response('<urlset></urlset>')]);

        try {
            $lists->refresh('ktc.ua');
            $this->fail('An empty list must not replace the old one.');
        } catch (RuntimeException) {
            $this->assertSame([self::LINK], $lists->find('ktc.ua', new ProductName(self::NAME)));
        }
    }

    public function test_one_job_per_store_and_one_summary(): void
    {
        Notification::fake();
        $this->trackedPrice(16000);
        $this->store('Telemart', 'telemart.ua');
        $this->fakeList([self::LINK => [self::NAME, 15500]]);

        $this->assertTrue(FindInOtherStoresJob::start($this->product, notifyWhenEmpty: true));

        Notification::assertSentToTimes($this->user, OtherStoresNotification::class, 1);
        Notification::assertSentTo($this->user, fn (OtherStoresNotification $notification): bool => $notification->added === ['KTC'] && $notification->review === 0);
        // The search is over, so a new one can start.
        Queue::fake();
        $this->assertTrue(FindInOtherStoresJob::start($this->product));
        $this->assertFalse(FindInOtherStoresJob::start($this->product));
    }

    public function test_new_products_are_searched_only_when_the_setting_is_on(): void
    {
        Queue::fake();
        Product::factory()->create();
        $this->artisan(FindInOtherStores::COMMAND)->assertSuccessful();
        Queue::assertNotPushed(FindInOtherStoresJob::class);

        $this->enable();
        Product::factory()->create();
        Queue::assertPushed(FindInOtherStoresJob::class, 1);
    }

    public function test_the_weekly_command_downloads_old_lists_and_searches_all_products(): void
    {
        $this->enable();
        Queue::fake();
        $this->fakeList([self::LINK => [self::NAME, 15500]]);

        $this->artisan(FindInOtherStores::COMMAND)->assertSuccessful();

        $this->assertTrue(ProductLists::new()->isFresh('ktc.ua'));
        Queue::assertPushed(FindInOtherStoresJob::class, fn (FindInOtherStoresJob $job): bool => $job->productId === $this->product->id);
    }

    public function test_the_review_list_accepts_and_rejects(): void
    {
        Queue::fake();
        $this->actingAs($this->user);
        [$first, $second] = [$this->suggestion('a'), $this->suggestion('b')];

        Livewire::test(ListListingSuggestions::class)
            ->assertCanSeeTableRecords([$first, $second])
            ->assertSee('Your product: '.self::NAME)
            ->callTableAction('accept', $first)
            ->callTableAction('reject', $second)
            ->assertCanNotSeeTableRecords([$first, $second]);

        $this->assertSame(SuggestionStatus::Accepted, $first->refresh()->status);
        $this->assertSame(SuggestionStatus::Rejected, $second->refresh()->status);
        Queue::assertPushed(AddUrlToProductJob::class, 1);
        Queue::assertPushed(fn (AddUrlToProductJob $job): bool => $job->url === $first->url && $job->userId === $this->user->id);
    }

    public function test_users_see_only_suggestions_for_their_own_products(): void
    {
        $suggestion = $this->suggestion('a');
        $this->actingAs(User::factory()->create());

        Livewire::test(ListListingSuggestions::class)->assertCanNotSeeTableRecords([$suggestion]);
        $this->assertNull(ListingSuggestionResource::getNavigationBadge());
    }

    public function test_the_product_page_starts_a_search_and_links_to_the_review_list(): void
    {
        Queue::fake();
        $this->actingAs($this->user);
        $this->suggestion('a');

        Livewire::test(ViewProduct::class, ['record' => $this->product->id])
            ->assertSee('1 page in other stores needs your review')
            ->callAction('find_in_other_stores')
            ->assertNotified('Searching other stores in the background');

        Queue::assertPushed(FindInOtherStoresJob::class, 1);
        $this->get(ListingSuggestionResource::urlForProduct($this->product))->assertOk()->assertSee('Galaxy a');
    }

    public function test_the_summary_is_translated(): void
    {
        app()->setLocale('uk');
        $data = (new OtherStoresNotification($this->product, ['KTC', '<b>X</b>'], 2))->toDatabase($this->user);

        $this->assertSame('Додано: KTC, &lt;b&gt;X&lt;/b&gt;. 2 магазини чекають на вашу перевірку.', $data['body']);
        $this->assertSame(['Переглянути товар', 'Перевірити'], collect($data['actions'])->pluck('label')->all());
    }

    private function find(): ?SuggestionStatus
    {
        return OtherStoreFinder::new()->find($this->product->refresh(), $this->store);
    }

    private function enable(): void
    {
        AppSettings::new()->fill(['find_in_other_stores' => true])->save();
        SettingsHelper::$settings = null;
    }

    private function suggestion(string $name): ListingSuggestion
    {
        return ListingSuggestion::create([
            'product_id' => $this->product->id,
            'store_id' => $this->store->id,
            'url' => 'https://ktc.ua/goods/'.$name,
            'url_normalized' => 'ktc.ua/goods/'.$name,
            'title' => 'Galaxy '.$name,
            'price' => 100,
            'currency' => 'UAH',
            'status' => SuggestionStatus::Pending,
            'reason' => SuggestionReason::Name,
        ]);
    }

    private function trackedPrice(float $price): void
    {
        $url = Url::factory()->create(['product_id' => $this->product->id, 'store_id' => $this->store('Allo', 'example-allo.ua')->id, 'url' => 'https://example-allo.ua/x']);
        $url->updatePrice($price);
    }

    private function store(string $name, string $domain): Store
    {
        return Store::factory()->create([
            'name' => $name,
            'domains' => [['domain' => $domain]],
            'settings' => ['scraper_service' => 'http', 'locale_settings' => ['locale' => 'uk', 'currency' => 'UAH']],
            'scrape_strategy' => [
                'title' => ['type' => 'selector', 'value' => 'h1'],
                'price' => ['type' => 'selector', 'value' => '.price'],
            ],
        ]);
    }

    /**
     * @param  array<string, array{0: string, 1: int}>  $pages  Link => title and price.
     */
    private function fakeList(array $pages): void
    {
        $loc = fn (string $url): string => "<url><loc>$url</loc></url>";

        Http::fake([
            'https://ktc.ua/sitemaps___KTC__all/sitemap.xml' => Http::response($loc('https://ktc.ua/sitemaps___KTC__all/sitemap1.xml').$loc('https://ktc.ua/other.xml')),
            'https://ktc.ua/sitemaps___KTC__all/sitemap1.xml' => Http::response(gzencode(implode('', array_map($loc, [...array_keys($pages), 'https://ktc.ua/about'])))),
            ...array_map(fn (array $page): PromiseInterface => Http::response("<html><head><title>$page[0]</title></head><body><h1>$page[0]</h1><span class=\"price\">$page[1]</span></body></html>"), $pages),
            '*' => Http::response('', 500),
        ]);
    }
}
