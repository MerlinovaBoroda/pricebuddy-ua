<?php

namespace Tests\Feature\Services;

use App\Console\Commands\CreateStores;
use App\Events\PriceCreatedEvent;
use App\Filament\Resources\ProductResource\Widgets\PriceHistoryChart;
use App\Filament\Resources\ProductResource\Widgets\PriceHistoryTable;
use App\Jobs\ImportArchivePricesJob;
use App\Models\Price;
use App\Models\Product;
use App\Models\Store;
use App\Models\Url;
use App\Models\User;
use App\Notifications\ArchivePricesNotification;
use App\Services\ArchivePrices\ArchiveImportResult;
use App\Services\ArchivePrices\ArchivePriceImporter;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The fixtures are cut from two Internet Archive copies of an ALLO page, saved in
 * January and August 2026.
 */
class ArchivePriceImporterTest extends TestCase
{
    use RefreshDatabase;

    private const string PAGE = 'https://allo.ua/ua/products/internet-planshety/planshet-apple-ipad-11-a16-wi-fi-128gb-blue-md4a4ty-a.html';

    private User $user;

    private Product $product;

    private Url $url;

    /** @var array<int, string> */
    private array $copyRequests = [];

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-15 12:00:00');
        Http::preventStrayRequests();
        Sleep::fake();

        $this->user = User::factory()->create();
        $this->artisan(CreateStores::COMMAND, ['country' => 'ukraine'])->assertExitCode(0);

        $this->product = Product::factory()->create(['user_id' => $this->user->getKey(), 'title' => 'Apple iPad 11 (A16) 128GB Blue']);
        $this->url = Url::create([
            'url' => self::PAGE,
            'product_id' => $this->product->getKey(),
            'store_id' => Store::where('slug', 'allo')->value('id'),
            'price_factor' => 1,
        ]);

        // PriceBuddy checked the page itself from 1 December.
        $this->check('2026-12-01 10:00:00', 23999);
        $this->check('2026-12-10 10:00:00', 23999);
    }

    private function check(string $date, float $price): Price
    {
        $record = $this->url->prices()->make(['price' => $price, 'scraped_price' => $price, 'unit_price' => $price, 'price_factor' => 1, 'store_id' => $this->url->store_id]);
        $record->created_at = Carbon::parse($date);
        $record->saveQuietly();

        return $record;
    }

    private function copy(string $day): string
    {
        return (string) file_get_contents(base_path("tests/Fixtures/Archive/allo-ipad-$day.html"));
    }

    /**
     * @param  array<string, mixed>  $copies  page bodies or responses by timestamp
     */
    private function fakeArchive(array $copies, ?string $cdx = null): void
    {
        $cdx ??= collect(array_keys($copies))->map(fn ($ts) => $ts.' '.self::PAGE)->implode("\n");

        Http::fake(function (Request $request) use ($copies, $cdx) {
            if (str_starts_with($request->url(), 'https://web.archive.org/cdx/search/cdx')) {
                return Http::response($cdx);
            }

            if (preg_match('#^https://web\.archive\.org/web/(\d{14})id_/#', $request->url(), $match)) {
                $this->copyRequests[] = $match[1];
                $copy = $copies[$match[1]] ?? Http::response('', 404);

                return is_string($copy) ? Http::response($copy) : $copy;
            }

            return Http::response('', 500);
        });
    }

    public function test_old_prices_are_read_from_the_copies(): void
    {
        Event::fake([PriceCreatedEvent::class]);
        $this->fakeArchive([
            '20260110041437' => $this->copy('20260110'),
            '20260820020339' => $this->copy('20260820'),
        ]);

        $result = app(ArchivePriceImporter::class)->import($this->url);

        $this->assertSame(2, $result->saved);
        $this->assertNull($result->stopReason);

        $imported = $this->url->prices()->where('source', Price::SOURCE_ARCHIVE)->reorder('created_at')->get();
        $this->assertSame(['2026-01-10', '2026-08-20'], $imported->map(fn (Price $p) => $p->created_at->toDateString())->all());
        $this->assertSame([18499.0, 23999.0], $imported->map(fn (Price $p) => (float) $p->price)->all());
        $this->assertTrue($imported->first()->isImported());

        // Imported prices send no alert.
        Event::assertNotDispatched(PriceCreatedEvent::class);
    }

    public function test_the_archive_is_asked_only_for_days_before_the_first_check(): void
    {
        $this->fakeArchive(['20260110041437' => $this->copy('20260110')]);

        app(ArchivePriceImporter::class)->import($this->url);

        Http::assertSent(function (Request $request): bool {
            return str_contains($request->url(), '/cdx/search/cdx')
                && str_contains($request->url(), 'url='.rawurlencode(self::PAGE))
                && str_contains($request->url(), 'from=20251215')
                && str_contains($request->url(), 'to=20261130')
                && str_contains($request->url(), 'filter=statuscode:200')
                && str_contains($request->url(), 'collapse=timestamp:8')
                && $request->hasHeader('User-Agent', config('price_buddy.archive_import.user_agent'));
        });
    }

    public function test_copies_on_or_after_the_first_check_are_not_read(): void
    {
        // The archive answers with more than was asked for.
        $this->fakeArchive([
            '20260110041437' => $this->copy('20260110'),
            '20261201080000' => $this->copy('20260820'),
            '20251101080000' => $this->copy('20260820'),
        ]);

        $result = app(ArchivePriceImporter::class)->import($this->url);

        $this->assertSame(1, $result->saved);
        $this->assertSame(['20260110041437'], $this->copyRequests);
    }

    public function test_the_product_data_is_used_when_the_store_rule_finds_nothing(): void
    {
        $page = (string) preg_replace('#<div class="product-trade">.*?</div>\s*</div>\s*</div>#s', '', $this->copy('20260820'));
        $this->assertStringNotContainsString('a-product-price__current', $page);

        $this->assertSame(23999.0, app(ArchivePriceImporter::class)->readPrice($page, $this->url));
    }

    public function test_a_compressed_copy_is_read(): void
    {
        $this->fakeArchive(['20260820020339' => gzencode($this->copy('20260820'))]);

        $this->assertSame(1, app(ArchivePriceImporter::class)->import($this->url)->saved);
    }

    public function test_a_price_far_from_the_usual_price_is_skipped(): void
    {
        $wrong = (string) preg_replace('/18[\s\x{a0}]?499/u', '959', $this->copy('20260110'));
        $this->fakeArchive([
            '20260110041437' => $wrong,
            '20260820020339' => $this->copy('20260820'),
        ]);

        $result = app(ArchivePriceImporter::class)->import($this->url);

        $this->assertSame(1, $result->saved);
        $this->assertSame(1, $result->rejected);
        $this->assertSame(0, $this->url->prices()->where('price', 959)->count());
    }

    public function test_a_price_outside_the_product_price_range_is_skipped(): void
    {
        $this->product->update(['ignore_price_below' => 20000]);
        $this->fakeArchive([
            '20260110041437' => $this->copy('20260110'),
            '20260820020339' => $this->copy('20260820'),
        ]);

        $result = app(ArchivePriceImporter::class)->import($this->url);

        $this->assertSame(1, $result->saved);
        $this->assertSame(1, $result->rejected);
    }

    public function test_too_many_requests_stops_the_import(): void
    {
        $this->fakeArchive([
            '20260110041437' => Http::response('', 429),
            '20260820020339' => $this->copy('20260820'),
        ]);

        $result = app(ArchivePriceImporter::class)->import($this->url);

        $this->assertSame(ArchiveImportResult::STOP_RATE_LIMITED, $result->stopReason);
        $this->assertSame(0, $result->saved);
        $this->assertSame(['20260110041437'], $this->copyRequests);
    }

    public function test_requests_wait_between_each_other(): void
    {
        $this->fakeArchive([
            '20260110041437' => $this->copy('20260110'),
            '20260820020339' => $this->copy('20260820'),
        ]);

        app(ArchivePriceImporter::class)->import($this->url);

        // One list and two copies: a pause before each request after the first.
        Sleep::assertSleptTimes(2);
        Sleep::assertSequence([Sleep::for(5)->seconds(), Sleep::for(5)->seconds()]);
    }

    public function test_at_most_the_set_number_of_copies_is_read(): void
    {
        config(['price_buddy.archive_import.max_copies' => 3]);
        $copies = [];
        for ($month = 1; $month <= 10; $month++) {
            $copies[sprintf('2026%02d15080000', $month)] = $this->copy('20260820');
        }
        $this->fakeArchive($copies);

        $result = app(ArchivePriceImporter::class)->import($this->url);

        $this->assertSame(3, $result->saved);
        // Spread over the whole period: the first, the middle and the last copy.
        $this->assertSame(['20260115080000', '20260615080000', '20261015080000'], $this->copyRequests);
    }

    public function test_running_again_adds_nothing_twice(): void
    {
        $this->fakeArchive([
            '20260110041437' => $this->copy('20260110'),
            '20260820020339' => $this->copy('20260820'),
        ]);

        app(ArchivePriceImporter::class)->import($this->url);
        $this->copyRequests = [];
        $again = app(ArchivePriceImporter::class)->import($this->url);

        $this->assertSame(0, $again->saved);
        $this->assertSame([], $this->copyRequests);
        $this->assertSame(2, $this->url->prices()->where('source', Price::SOURCE_ARCHIVE)->count());
    }

    public function test_a_listing_without_a_check_is_skipped(): void
    {
        $this->url->prices()->delete();
        $this->fakeArchive(['20260110041437' => $this->copy('20260110')]);

        $result = app(ArchivePriceImporter::class)->import($this->url);

        $this->assertSame(1, $result->skippedListings);
        Http::assertNothingSent();
    }

    public function test_imported_prices_do_not_change_what_alerts_compare_with(): void
    {
        $this->fakeArchive(['20260110041437' => $this->copy('20260110')]);
        app(ArchivePriceImporter::class)->import($this->url);

        $new = $this->check('2026-12-15 11:00:00', 22999);
        $this->product->update(['notify_percent' => 10]);

        // The change is counted from the last check, not from an older imported price.
        $this->assertSame(23999.0, (float) $this->url->previousPrice($new)?->price);
        // The percent target starts at the first check, not at an imported price.
        $this->assertFalse($this->product->fresh()->shouldNotifyOnPrice($new));
    }

    public function test_the_job_imports_and_tells_the_user(): void
    {
        $this->fakeArchive([
            '20260110041437' => $this->copy('20260110'),
            '20260820020339' => $this->copy('20260820'),
        ]);

        $this->assertTrue(ImportArchivePricesJob::start($this->product));

        $notification = $this->user->notifications()->latest()->first();
        $this->assertSame(ArchivePricesNotification::class, $notification->type);
        $this->assertStringContainsString('Imported 2 old prices from the Internet Archive.', $notification->data['body']);
        $this->assertFalse(ImportArchivePricesJob::isRunning($this->product));

        // The chart and statistics include the old prices.
        $history = $this->product->fresh()->getPriceHistoryCached();
        $this->assertSame(18499.0, (float) $history->get($this->url->getKey())->get('2026-01-10'));
    }

    public function test_the_notice_is_in_ukrainian(): void
    {
        app()->setLocale('uk');
        $result = new ArchiveImportResult;
        $result->saved = 2;
        $result->rejected = 5;

        $body = (new ArchivePricesNotification($this->product, $result))->toDatabase($this->user)['body'];

        $this->assertSame('Імпортовано 2 старі ціни з Інтернет-архіву. 5 цін пропущено, бо вони далекі від звичайної.', $body);
    }

    public function test_the_history_tab_starts_an_import(): void
    {
        Queue::fake();
        $this->actingAs($this->user);

        Livewire::test(PriceHistoryTable::class, ['record' => $this->product])
            ->assertTableActionVisible('import_archive_prices')
            ->assertTableActionHidden('delete_archive_prices')
            ->callTableAction('import_archive_prices')
            ->assertNotified();

        Queue::assertPushed(ImportArchivePricesJob::class, fn (ImportArchivePricesJob $job) => $job->productId === $this->product->getKey());
    }

    public function test_another_user_cannot_start_an_import(): void
    {
        Queue::fake();
        $this->actingAs(User::factory()->create());

        try {
            Livewire::test(PriceHistoryTable::class, ['record' => $this->product])->callTableAction('import_archive_prices');
        } catch (\Throwable) {
            // Refused before the table renders.
        }

        Queue::assertNotPushed(ImportArchivePricesJob::class);
    }

    public function test_imported_prices_can_be_deleted_together(): void
    {
        $this->fakeArchive([
            '20260110041437' => $this->copy('20260110'),
            '20260820020339' => $this->copy('20260820'),
        ]);
        app(ArchivePriceImporter::class)->import($this->url);
        $this->actingAs($this->user);

        Livewire::test(PriceHistoryTable::class, ['record' => $this->product])
            ->assertTableActionVisible('delete_archive_prices')
            ->callTableAction('delete_archive_prices');

        $this->assertSame(0, $this->url->prices()->where('source', Price::SOURCE_ARCHIVE)->count());
        $this->assertSame(2, $this->url->prices()->whereNull('prices.source')->count());
    }

    public function test_the_chart_draws_imported_prices_hollow(): void
    {
        $this->fakeArchive(['20260110041437' => $this->copy('20260110')]);
        app(ArchivePriceImporter::class)->import($this->url);
        $this->product->updatePriceCache();

        $chart = new PriceHistoryChart;
        $chart->record = $this->product->fresh();
        $data = (fn () => $this->getData())->call($chart);

        $dataset = $data['datasets'][0];
        $days = collect($dataset['data'])->keys()->values();
        $colors = collect($dataset['pointBackgroundColor'])->values();

        $this->assertSame('rgba(0, 0, 0, 0)', $colors[$days->search('2026-01-10')]);
        $this->assertNotSame('rgba(0, 0, 0, 0)', $colors[$days->search('2026-12-01')]);
    }
}
