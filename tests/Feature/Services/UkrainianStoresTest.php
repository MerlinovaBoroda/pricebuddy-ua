<?php

namespace Tests\Feature\Services;

use App\Console\Commands\CreateStores;
use App\Enums\ScraperService;
use App\Enums\StockStatus;
use App\Models\Store;
use App\Services\Helpers\CurrencyHelper;
use App\Services\Scrapers\Providers\Badseller\BadsellerProvider;
use App\Services\ScrapeUrl;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The fixtures are cut from product pages saved in December 2026.
 */
class UkrainianStoresTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('price_buddy.scraper_api_url', 'http://scraper:3000');
        Http::preventStrayRequests();

        $this->artisan(CreateStores::COMMAND, ['country' => 'ukraine'])->assertExitCode(0);
    }

    #[DataProvider('productPages')]
    public function test_preset_reads_the_product_page(
        string $slug,
        string $fixture,
        string $title,
        ?float $price,
        ?string $image,
        StockStatus $status,
    ): void {
        $store = Store::where('slug', $slug)->firstOrFail();
        $result = $this->scrape($store, $this->fixture($fixture));

        $this->assertSame($title, $result['title']);
        $this->assertSame($image, $result['image']);
        $this->assertSame($status, ScrapeUrl::resolveStockStatus($result, $store->scrape_strategy->availability));
        $this->assertTrue(ScrapeUrl::hasStockResult($result, $store->scrape_strategy->availability));

        if ($price === null) {
            $this->assertNull($result['price']);
        } else {
            $this->assertSame($price, CurrencyHelper::toFloat($result['price'], $store->locale, $store->currency));
        }
    }

    /**
     * @return array<string, array{string, string, string, ?float, ?string, StockStatus}>
     */
    public static function productPages(): array
    {
        return [
            'Prom' => [
                'prom-ua', 'prom-in-stock',
                "Карта пам'яті T&G MicroSDXC 64GB Class 10 UHS-I U1 + SD-адаптер EL0227", 445.0,
                'https://images.prom.ua/5770037395_w640_h640_karta-pamyati-t-and-g.jpg',
                StockStatus::InStock,
            ],
            'Prom, out of stock' => [
                'prom-ua', 'prom-out-of-stock',
                'Смартфон samsung galaxy s10 8/128gb white', 18990.0,
                'https://images.prom.ua/3072314878_w640_h640_smartfon-samsung-galaxy.jpg',
                StockStatus::OutOfStock,
            ],
            'Foxtrot, discounted' => [
                'foxtrot', 'foxtrot-in-stock',
                'Ігровий ноутбук ASUS TUF Gaming A15 FA506NCG-HN342 Graphite Black (90NR0JF7-M00T80)', 63999.0,
                'https://files.foxtrot.com.ua/PhotoNew/img_0_58_33177_0_1_OqcA9H.jpg',
                StockStatus::InStock,
            ],
            'Foxtrot, out of stock' => [
                'foxtrot', 'foxtrot-out-of-stock',
                'Смартфон SAMSUNG Galaxy S10 8/128Gb Duos Black (SM-G973FZKDSEK)', 15399.0,
                'https://files.foxtrot.com.ua/PhotoNew/img_0_60_6646_6_xeCzpB.jpg',
                StockStatus::OutOfStock,
            ],
            'Allo, discounted variant' => [
                'allo', 'allo-variant-in-stock',
                'Кондиціонер Mijia Air Conditioner Pro Eco 2.6 kW (ASH-09WO/N1C3-EU)', 25999.0,
                'https://i.allo.ua/media/catalog/product/cache/3/image/468x468/602f0fa2c1f0d1ba5e241f914e856ff9/i/m/img_v3_02jn_07b3fbbe-8211-4ee6-9d04-577b60f5fa6l.webp',
                StockStatus::InStock,
            ],
            'Allo, out of stock' => [
                'allo', 'allo-out-of-stock',
                'Смартфон Samsung Galaxy S10 G973F DS 8/128GB Black', 11709.0,
                'https://i.allo.ua/media/catalog/product/cache/3/image/468x468/602f0fa2c1f0d1ba5e241f914e856ff9/import/831013818631281.webp',
                StockStatus::OutOfStock,
            ],
            'MOYO, discounted' => [
                'moyo', 'moyo-in-stock',
                'Навушники Koss KPH7 Over-Ear Wireless Mic (197229.101)', 819.0,
                'https://i.moyo.ua/img/products/5482/86_600.jpg',
                StockStatus::InStock,
            ],
            'MOYO, out of stock' => [
                'moyo', 'moyo-out-of-stock',
                'Ноутбук Microsoft Surface Laptop 5 (RBH-00001)', 106999.0,
                'https://i.moyo.ua/img/products/5380/78_600.jpg',
                StockStatus::OutOfStock,
            ],
            // The old price (872) comes first on the page, also as itemprop="price".
            'Epicentr, discounted' => [
                'epicentr', 'epicentr-in-stock',
                'Ґрунтовка глибокопроникна Ceresit CT 17 Супер 10 л', 789.3,
                'https://cdn.27.ua/799/65/66/25958_5.jpeg',
                StockStatus::InStock,
            ],
            'Epicentr, out of stock without a price' => [
                'epicentr', 'epicentr-out-of-stock',
                'Індикатор наявності напруги ETI SON-1', null,
                'https://cdn.27.ua/799/96/f8/366328_2.jpeg',
                StockStatus::OutOfStock,
            ],
            'Citrus, discounted' => [
                'citrus', 'citrus-in-stock',
                'Навушники Samsung Galaxy Buds4 Pro White', 8999.0,
                'https://cdn.citrus.ua/uploads/shop/1/7/1772009570-buds4-pro-white-01.webp',
                StockStatus::InStock,
            ],
            'Citrus, out of stock' => [
                'citrus', 'citrus-out-of-stock',
                'Вологозахищена акустика Divoom Voombox-outdoor (3GEN) BT (black)', 2299.0,
                'https://cdn.citrus.ua/uploads/shop/4/c/4c5e955e5e7ed0c6b46f5d4702f10d47.jpg',
                StockStatus::OutOfStock,
            ],
            'Telemart, discounted' => [
                'telemart', 'telemart-in-stock',
                'Монітор Gigabyte 24.5" GS25F2A Black / SS-IPS / 240 Гц', 5999.0,
                'https://img.telemart.ua/829456-1070809/gigabyte-245-gs25f2a-black.jpg',
                StockStatus::InStock,
            ],
            'Telemart, out of stock without a price' => [
                'telemart', 'telemart-out-of-stock',
                'Монітор Asus 26.5" ROG Swift OLED PG27UCWM (90LM0CY1-B01971) Black / WOLED / 240 Гц', null,
                'https://img.telemart.ua/906184-1247491/asus-265-rog-swift-oled-pg27ucwm-90lm0cy1-b01971-black.jpg',
                StockStatus::OutOfStock,
            ],
            'MAUDAU, discounted' => [
                'maudau', 'maudau-in-stock',
                'Термос Fissman 350 мл ліловий (9630)', 379.0,
                'https://image.maudau.com.ua/webp/size/lg/products/1b/fa/79/1bfa79483b06d206daeecf90fcf6a51e.jpg',
                StockStatus::InStock,
            ],
            'Kasta, discounted with a lower card price' => [
                'kasta', 'kasta-in-stock',
                'Страйпи фруктово-ягідні Асорті, 98 г Bob Snail (378176703)', 119.0,
                'https://cdn.kasta.ua/image/460/s3/supplier_provided_link/feed/858/8a6/a66/4c7/8ce/4e9/076/e8c/c0c.jpeg',
                StockStatus::InStock,
            ],
            'Kasta, out of stock' => [
                'kasta', 'kasta-out-of-stock',
                'Чорні кросівки чоловічі демісезон No Brand', 3485.0,
                'https://cdn.kasta.ua/image/460/s3/supplier_provided_link/feed/ef1/30f/258/43d/90b/062/fd1/8c7/a8f.jpeg',
                StockStatus::OutOfStock,
            ],
            'KTC, discounted' => [
                'ktc', 'ktc-in-stock',
                'Смартфон Samsung Galaxy A37 5G 8/256GB Charcoal (SM-A376BZAGEUC)', 24299.0,
                'https://img.ktc.ua/img/base/1_sq/7/841927.jpg',
                StockStatus::InStock,
            ],
            'KTC, made to order' => [
                'ktc', 'ktc-back-order',
                'Крісло GamePro FGC750 Fabric Dark Blue (FGC750DB)', 11999.0,
                'https://img.ktc.ua/img/base/1_sq/5/603355.jpg',
                StockStatus::BackOrder,
            ],
            'KTC, sold without a price' => [
                'ktc', 'ktc-sold',
                'Електрична зубна щітка Laifen Wave PRO Pink (1TB92-P-XX-PK-002)', null,
                'https://img.ktc.ua/img/base/1_sq/4/883794.jpg',
                StockStatus::OutOfStock,
            ],
            'ATB, with a lower card price' => [
                'atb', 'atb-card-price',
                'Горілка 0,5 л Українська Класична 40% об ск/бут', 121.9,
                'https://src.zakaz.atbmarket.com/cache/photos/107509/catalog_product_main_107509.jpg',
                StockStatus::InStock,
            ],
            'ATB, out of stock without a price' => [
                'atb', 'atb-out-of-stock',
                'Льодоступи з 10 шипами', null,
                null,
                StockStatus::OutOfStock,
            ],
            'Stylus, discounted' => [
                'stylus', 'stylus-in-stock',
                'Наушники Samsung Galaxy Buds3 Pro White (SM-R630NZWA)', 7211.0,
                'https://cdn.stls.store/cdn_thumbs_webp/500-500/gallery/38/70/3530898.jpeg.webp',
                StockStatus::InStock,
            ],
            'Stylus, out of stock' => [
                'stylus', 'stylus-out-of-stock',
                'Смартфон CMF by Nothing Phone 2 Pro 8/256Gb Orange', 12499.0,
                'https://cdn.stls.store/cdn_thumbs_webp/500-500/gallery/9c/89/3900381.jpeg.webp',
                StockStatus::OutOfStock,
            ],
            'MAKEUP, preselected volume' => [
                'makeup', 'makeup-volumes',
                'Hugo Boss BOSS Bottled Infinite', 1821.0,
                'https://u.makeup.com.ua/b/bp/bpux38asfzdv.jpg',
                StockStatus::InStock,
            ],
            'MAKEUP, out of stock with a price of 0' => [
                'makeup', 'makeup-out-of-stock',
                'Bosphaera Tabu', null,
                'https://u.makeup.com.ua/u/ui/uiv707sumpi2.jpg',
                StockStatus::OutOfStock,
            ],
        ];
    }

    /**
     * Not seen on a live page: these stores use schema.org names, so the other names are
     * mapped too.
     */
    #[DataProvider('schemaStatuses')]
    public function test_other_schema_statuses_are_mapped(string $slug, string $fixture, string $status, StockStatus $expected): void
    {
        $store = Store::where('slug', $slug)->firstOrFail();
        $html = str_replace('InStock', $status, $this->fixture($fixture), $count);

        $this->assertGreaterThan(0, $count);
        $this->assertSame(
            $expected,
            ScrapeUrl::resolveStockStatus($this->scrape($store, $html), $store->scrape_strategy->availability),
        );
    }

    /**
     * @return iterable<string, array{string, string, string, StockStatus}>
     */
    public static function schemaStatuses(): iterable
    {
        foreach (['foxtrot' => 'foxtrot-in-stock', 'moyo' => 'moyo-in-stock', 'citrus' => 'citrus-in-stock'] as $slug => $fixture) {
            yield $slug.' pre-order' => [$slug, $fixture, 'PreOrder', StockStatus::PreOrder];
            yield $slug.' back order' => [$slug, $fixture, 'BackOrder', StockStatus::BackOrder];
            yield $slug.' discontinued' => [$slug, $fixture, 'Discontinued', StockStatus::Discontinued];
        }
    }

    /**
     * Prom and MOYO redirect some removed products to a category page.
     */
    #[DataProvider('slugs')]
    public function test_a_category_page_is_not_read_as_a_product(string $slug): void
    {
        $store = Store::where('slug', $slug)->firstOrFail();
        $result = $this->scrape($store, '<html><head><title>Смартфони</title><meta property="og:image" content="https://example.com/a.jpg"></head>'
            .'<body><h1>Смартфони</h1><span>18 399 ₴</span></body></html>');

        $this->assertNull($result['title']);
        $this->assertNull($result['price']);
        $this->assertFalse(ScrapeUrl::hasStockResult($result, $store->scrape_strategy->availability));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function slugs(): array
    {
        return [
            'Prom' => ['prom-ua'],
            'Foxtrot' => ['foxtrot'],
            'Allo' => ['allo'],
            'MOYO' => ['moyo'],
            'Epicentr' => ['epicentr'],
            'Citrus' => ['citrus'],
            'Telemart' => ['telemart'],
            'MAUDAU' => ['maudau'],
            'Kasta' => ['kasta'],
            'KTC' => ['ktc'],
            'ATB' => ['atb'],
            'Stylus' => ['stylus'],
            'MAKEUP' => ['makeup'],
        ];
    }

    /**
     * A category page of these stores has a Product JSON-LD with the price of another
     * product. Stylus redirects removed products to such a page.
     */
    #[DataProvider('categoryPagesWithProductData')]
    public function test_product_data_of_a_category_page_is_ignored(string $slug): void
    {
        $store = Store::where('slug', $slug)->firstOrFail();
        $result = $this->scrape($store, $this->fixture($slug.'-category'));

        $this->assertNull($result['title']);
        $this->assertNull($result['price']);
        $this->assertFalse(ScrapeUrl::hasStockResult($result, $store->scrape_strategy->availability));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function categoryPagesWithProductData(): array
    {
        return [
            'MAUDAU' => ['maudau'],
            'Stylus' => ['stylus'],
        ];
    }

    public function test_makeup_reads_the_price_of_the_tracked_volume(): void
    {
        $store = Store::where('slug', 'makeup')->firstOrFail();
        $html = $this->fixture('makeup-volumes');

        // Ukrainian and European stock of 50 ml have the same label, so the id decides.
        foreach (['1626395' => 2969.0, '1626395_3' => 1910.0] as $id => $price) {
            $result = $this->scrape($store, $html, ['variant' => ['values' => ['50ml'], 'id' => (string) $id]]);

            $this->assertSame($price, CurrencyHelper::toFloat($result['price'], $store->locale, $store->currency));
            $this->assertSame(StockStatus::InStock, ScrapeUrl::resolveStockStatus($result, $store->scrape_strategy->availability));
        }
    }

    public function test_presets_use_hryvnia_the_expected_scraper_and_match_both_hosts(): void
    {
        $this->assertSame(15, Store::count());

        foreach (Store::all() as $store) {
            $this->assertSame('uk_UA', $store->locale, $store->slug);
            $this->assertSame('UAH', $store->currency, $store->slug);
            $this->assertSame(
                match ($store->slug) {
                    'makeup' => ScraperService::Api->value,
                    'rozetka', 'badseller' => BadsellerProvider::KEY,
                    default => ScraperService::Http->value,
                },
                $store->scraper_service,
                $store->slug,
            );

            foreach ($store->domains as $domain) {
                $match = ScrapeUrl::new('https://'.$domain['domain'].'/some-product')->getStore();

                $this->assertTrue($store->is($match), $domain['domain']);
            }
        }

        Http::assertNothingSent();
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    protected function scrape(Store $store, string $html, array $options = []): array
    {
        Http::fake([
            'http://scraper:3000/*' => Http::response(['fullContent' => $html]),
            '*' => Http::response($html),
        ]);

        return ScrapeUrl::new($store->test_url)
            ->setMaxAttempts(1)
            ->setLogErrors(false)
            ->setSendUiNotifications(false)
            ->scrape($options);
    }

    protected function fixture(string $name): string
    {
        return file_get_contents(base_path('tests/Fixtures/Ukraine/'.$name.'.html'));
    }
}
