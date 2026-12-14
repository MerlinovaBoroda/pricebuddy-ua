<?php

use App\Enums\ScraperService;
use App\Enums\ScraperStrategyType;

$schemaOrg = ['value' => null, 'type' => 'schema_org'];

$ogImage = [
    'value' => 'meta[property="og:image"]|content',
    'type' => 'selector',
];

// For stores that show a schema.org status outside of a Product JSON-LD node, where the
// "schema_org" strategy cannot read it.
$schemaStatusMatch = [
    'out_of_stock' => ['type' => 'regex', 'value' => 'OutOfStock|SoldOut'],
    'pre_order' => ['type' => 'regex', 'value' => 'PreOrder|PreSale'],
    'back_order' => ['type' => 'regex', 'value' => 'BackOrder'],
    'discontinued' => ['type' => 'regex', 'value' => 'Discontinued'],
    'default' => 'in_stock',
];

$settings = fn (string $testUrl, array $extra = []): array => [
    'scraper_service' => ScraperService::Http->value,
    'scraper_service_settings' => '',
    'test_url' => $testUrl,
    'locale_settings' => [
        'locale' => 'uk_UA',
        'currency' => 'UAH',
    ],
    ...$extra,
];

return [
    [
        'name' => 'Prom.ua',
        'slug' => 'prom-ua',
        'domains' => [
            ['domain' => 'prom.ua'],
            ['domain' => 'www.prom.ua'],
        ],
        // The JSON-LD name contains HTML entities, such as "&#39;", so use the heading.
        'scrape_strategy' => [
            'title' => [
                'value' => 'h1[data-qaid="product_name"]',
                'type' => 'selector',
            ],
            'price' => $schemaOrg,
            'image' => $schemaOrg,
            'availability' => $schemaOrg,
        ],
        'settings' => $settings('https://prom.ua/ua/p2745015464-karta-pamyati-memory.html'),
    ],
    [
        'name' => 'Фокстрот',
        'slug' => 'foxtrot',
        'domains' => [
            ['domain' => 'foxtrot.com.ua'],
            ['domain' => 'www.foxtrot.com.ua'],
        ],
        // The Product JSON-LD is missing when a product is out of stock. The attributes
        // of the main element are always there.
        'scrape_strategy' => [
            'title' => [
                'value' => 'main[data-product-container]|data-title',
                'type' => 'selector',
            ],
            'price' => [
                'value' => 'main[data-product-container]|data-price',
                'type' => 'selector',
            ],
            'image' => $ogImage,
            'availability' => [
                'value' => 'main[data-product-container]|data-variant',
                'type' => 'selector',
                'match' => $schemaStatusMatch,
            ],
        ],
        'settings' => $settings('https://www.foxtrot.com.ua/uk/shop/noutbuki-asus-fa506ncg-hn342.html'),
    ],
    [
        'name' => 'АЛЛО',
        'slug' => 'allo',
        'domains' => [
            ['domain' => 'allo.ua'],
            ['domain' => 'www.allo.ua'],
        ],
        // A product with variants has a ProductGroup JSON-LD that lists every variant, not
        // the one on the page, so the visible price and status are used.
        'scrape_strategy' => [
            'title' => [
                'value' => 'h1.p-view__header-title',
                'type' => 'selector',
            ],
            'price' => [
                'value' => '.product-trade__a-product-price .a-product-price__current',
                'type' => 'selector',
            ],
            'image' => $ogImage,
            'availability' => [
                'value' => '.product-trade__stock-label',
                'type' => 'selector',
                'match' => [
                    'out_of_stock' => ['type' => 'regex', 'value' => 'немає|нет в наличии|закінчився|закончился'],
                    'default' => 'in_stock',
                ],
            ],
        ],
        'settings' => $settings('https://allo.ua/ua/naushniki/naushniki-oppo-enco-x4-etem2-glacier-white.html'),
    ],
    [
        'name' => 'MOYO',
        'slug' => 'moyo',
        'domains' => [
            ['domain' => 'moyo.ua'],
            ['domain' => 'www.moyo.ua'],
        ],
        'scrape_strategy' => [
            'title' => [
                'value' => 'h1[data-testid="product-title"]',
                'type' => 'selector',
            ],
            'price' => [
                'value' => '.js-current-price meta[itemprop="price"]|content',
                'type' => 'selector',
            ],
            'image' => $ogImage,
            'availability' => [
                'value' => '.js-current-price link[itemprop="availability"]|href',
                'type' => 'selector',
                'match' => $schemaStatusMatch,
            ],
        ],
        'settings' => $settings('https://www.moyo.ua/ua/smartfon_samsung_galaxy_a27_8_256gb_light_pink_sm-a276bliceuc/774177.html'),
    ],
    [
        'name' => 'Епіцентр',
        'slug' => 'epicentr',
        'domains' => [
            ['domain' => 'epicentrk.ua'],
            ['domain' => 'www.epicentrk.ua'],
        ],
        // The first itemprop="price" on a discounted page is the old price, so use the
        // main price element. Class names are generated, so none are used here.
        'scrape_strategy' => [
            'title' => [
                'value' => 'h1[data-product-name]',
                'type' => 'selector',
            ],
            'price' => [
                'value' => '[data-testid="product-main-price"]|content',
                'type' => 'selector',
            ],
            'image' => $ogImage,
            // Only an unavailable product has this text, and it has no price either.
            'availability' => [
                'value' => '//p[contains(., "Цього товару немає") or contains(., "Этого товара нет")]',
                'type' => ScraperStrategyType::xPath->value,
                'match' => [
                    'out_of_stock' => ['type' => 'regex', 'value' => 'немає в наявності|нет в наличии'],
                    'default' => 'in_stock',
                ],
            ],
        ],
        'settings' => $settings(
            'https://epicentrk.ua/ua/shop/gruntovka-glubokopronikayushchaya-ceresit-ct-17-super-10l.html',
            ['missing_price_out_of_stock' => true],
        ),
    ],
    [
        'name' => 'Цитрус',
        'slug' => 'citrus',
        'domains' => [
            ['domain' => 'citrus.ua'],
            ['domain' => 'www.citrus.ua'],
            ['domain' => 'ctrs.com.ua'],
            ['domain' => 'www.ctrs.com.ua'],
        ],
        'scrape_strategy' => [
            'title' => $schemaOrg,
            'price' => $schemaOrg,
            'image' => $schemaOrg,
            'availability' => $schemaOrg,
        ],
        'settings' => $settings('https://citrus.ua/naushniki/navushniki-samsung-galaxy-buds4-pro-white-788035.html'),
    ],
    [
        'name' => 'Telemart',
        'slug' => 'telemart',
        'domains' => [
            ['domain' => 'telemart.ua'],
            ['domain' => 'www.telemart.ua'],
        ],
        'scrape_strategy' => [
            'title' => $schemaOrg,
            'price' => $schemaOrg,
            'image' => $schemaOrg,
            'availability' => $schemaOrg,
        ],
        'settings' => $settings('https://telemart.ua/ua/products/gigabyte-245-gs25f2a-black/'),
    ],
];
