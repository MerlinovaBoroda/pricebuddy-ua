<?php

use App\Enums\ScraperService;
use App\Enums\ScraperStrategyType;
use App\Enums\VariantSourceType;
use App\Services\Scrapers\Providers\Badseller\BadsellerProvider;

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
    [
        'name' => 'MAUDAU',
        'slug' => 'maudau',
        'domains' => [
            ['domain' => 'maudau.com.ua'],
            ['domain' => 'www.maudau.com.ua'],
        ],
        // A category page also has a Product JSON-LD, with the lowest price of the whole
        // category, so the title and price come from elements of the product page only.
        'scrape_strategy' => [
            'title' => [
                'value' => 'h1[product-testid="productTitle"]',
                'type' => 'selector',
            ],
            'price' => [
                'value' => '[data-testid="productSideBlock"] [data-testid="finalPrice"]',
                'type' => 'selector',
            ],
            'image' => $ogImage,
            'availability' => $schemaOrg,
        ],
        'settings' => $settings('https://maudau.com.ua/product/termos-fissman-350-ml-lilovyi-9630'),
    ],
    [
        'name' => 'Kasta',
        'slug' => 'kasta',
        'domains' => [
            ['domain' => 'kasta.ua'],
            ['domain' => 'www.kasta.ua'],
        ],
        // The page also shows lower prices that need a Kasta card. The JSON-LD has the
        // price for everyone.
        'scrape_strategy' => [
            'title' => $schemaOrg,
            'price' => $schemaOrg,
            'image' => $schemaOrg,
            'availability' => $schemaOrg,
        ],
        'settings' => $settings('https://kasta.ua/uk/product/30583928:33126731/'),
    ],
    [
        'name' => 'КТС',
        'slug' => 'ktc',
        'domains' => [
            ['domain' => 'ktc.ua'],
            ['domain' => 'www.ktc.ua'],
        ],
        // A sold product has no Product JSON-LD and no price.
        'scrape_strategy' => [
            'title' => [
                'value' => 'h1.product__title',
                'type' => 'selector',
            ],
            'price' => $schemaOrg,
            'image' => $ogImage,
            'availability' => [
                'value' => '.product__availability',
                'type' => 'selector',
                'match' => [
                    'out_of_stock' => ['type' => 'regex', 'value' => 'продано|немає'],
                    'back_order' => ['type' => 'regex', 'value' => 'під замовлення'],
                    'pre_order' => ['type' => 'regex', 'value' => 'передзамовлення'],
                    'default' => 'in_stock',
                ],
            ],
        ],
        'settings' => $settings('https://ktc.ua/goods/smartfon_samsung_galaxy_a37_5g_8256gb_charcoal_sm_a376bzageuc.html'),
    ],
    [
        'name' => 'АТБ',
        'slug' => 'atb',
        'domains' => [
            ['domain' => 'atbmarket.com'],
            ['domain' => 'www.atbmarket.com'],
        ],
        // The JSON-LD name is the long page title, so use the heading. An unavailable
        // product has no Product JSON-LD, and its og:image is the store logo.
        'scrape_strategy' => [
            'title' => [
                'value' => 'h1.product-page__title',
                'type' => 'selector',
            ],
            'price' => $schemaOrg,
            'image' => $schemaOrg,
            'availability' => [
                'value' => '.available-tag__text',
                'type' => 'selector',
                'match' => [
                    'out_of_stock' => ['type' => 'regex', 'value' => 'немає|нет в наличии'],
                    'default' => 'in_stock',
                ],
            ],
        ],
        'settings' => $settings('https://www.atbmarket.com/product/pasta-zubna-100-ml-lacalut-aktiv-herbal-zahist-vid-parodontitu-kup'),
    ],
    [
        'name' => 'Stylus',
        'slug' => 'stylus',
        'domains' => [
            ['domain' => 'stls.store'],
            ['domain' => 'www.stls.store'],
            ['domain' => 'stylus.ua'],
            ['domain' => 'www.stylus.ua'],
        ],
        // Removed products redirect to a category page that has a Product JSON-LD with the
        // price of another product, so use elements of the product page only.
        'scrape_strategy' => [
            'title' => [
                'value' => 'h1.product-title',
                'type' => 'selector',
            ],
            'price' => [
                'value' => 'meta[property="product:price.amount"]|content',
                'type' => 'selector',
            ],
            'image' => $ogImage,
            'availability' => $schemaOrg,
        ],
        'settings' => $settings('https://stls.store/uk/samsung-galaxy-buds3-pro-white-sm-r630nzwasek-p1326590c102.html'),
    ],
    [
        'name' => 'MAKEUP',
        'slug' => 'makeup',
        'domains' => [
            ['domain' => 'makeup.com.ua'],
            ['domain' => 'www.makeup.com.ua'],
        ],
        // Product pages run a browser check, so plain HTTP requests get no product. The
        // microdata price of an unavailable product is "0", so use the visible price.
        'scrape_strategy' => [
            'title' => [
                'value' => 'h1.ProductInformation__title',
                'type' => 'selector',
            ],
            'price' => [
                'value' => '.ProductBuySection__container .Price__priceCurrent',
                'type' => 'selector',
            ],
            'image' => $ogImage,
            'availability' => [
                'value' => '.ProductBuySection__container > link[itemprop="availability"]|href',
                'type' => 'selector',
                'match' => $schemaStatusMatch,
            ],
            // Volumes and shades share one link. The same volume can be listed twice, from
            // Ukrainian and European stock, with different ids and prices.
            'variants' => [
                'type' => VariantSourceType::Dom->value,
                'value' => '.ProductBuySection__variant',
                'options' => ['.ProductBuySection__title'],
                'price' => 'meta[itemprop="price"]|content',
                'id' => '|id',
                'out_of_stock' => 'link[itemprop="availability"][href$="OutOfStock"]',
            ],
        ],
        'settings' => $settings('https://makeup.com.ua/ua/product/1623708/', [
            'scraper_service' => ScraperService::Api->value,
            'scraper_service_settings' => 'sleep=5000',
        ]),
    ],
    [
        'name' => 'Rozetka',
        'slug' => 'rozetka',
        // The section subdomains, such as hard.rozetka.com.ua, belong to the first domain.
        'domains' => [
            ['domain' => 'rozetka.com.ua'],
        ],
        'scrape_strategy' => [
            'title' => $schemaOrg,
            'price' => $schemaOrg,
            'image' => $schemaOrg,
            'availability' => $schemaOrg,
        ],
        'settings' => $settings('https://rozetka.com.ua/ua/apple-iphone-18-pro-max-256gb-burgundy/p620419886/', [
            // Rozetka blocks automated requests, so the price comes from badseller.net.
            'scraper_service' => BadsellerProvider::KEY,
        ]),
    ],
    [
        // Alcohol cards: one card has the prices of several shops, such as Rozetka and Сільпо.
        'name' => 'BADSELLER',
        'slug' => 'badseller',
        'domains' => [
            ['domain' => 'badseller.net'],
            ['domain' => 'www.badseller.net'],
        ],
        'scrape_strategy' => [
            'title' => $schemaOrg,
            'price' => $schemaOrg,
            'image' => $schemaOrg,
            'availability' => $schemaOrg,
            // The shop is the variant. Without one, the price is the lowest in stock.
            'variants' => [
                'type' => VariantSourceType::Json->value,
                'path' => 'shops',
                'options' => ['name'],
                'price' => 'price',
                'id' => 'id',
                'availability' => 'in_stock',
            ],
        ],
        'settings' => $settings('https://badseller.net/alcohol/3-viski-johnnie-walker-red-label-vitrimka-4-roki-1-l-40-5000267013602', [
            'scraper_service' => BadsellerProvider::KEY,
        ]),
    ],
];
