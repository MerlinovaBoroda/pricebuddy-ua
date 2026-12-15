<?php

use App\Enums\ScraperStrategyType;

return [
    /*
    |--------------------------------------------------------------------------
    | Help link in sidebar.
    |--------------------------------------------------------------------------
    */
    'help_url' => env('HELP_URL', 'https://pricebuddy.jez.me?ref=pb-app'),

    /*
    |--------------------------------------------------------------------------
    | How many products to scrape at a time.
    |--------------------------------------------------------------------------
    */
    'chunk_size' => 10,

    /*
    |--------------------------------------------------------------------------
    | The url to the scraper service.
    |--------------------------------------------------------------------------
    */
    'scraper_api_url' => env('SCRAPER_BASE_URL', 'http://scraper:3000'),

    /*
    |--------------------------------------------------------------------------
    | Let the scrapers fetch private and reserved hosts.
    |--------------------------------------------------------------------------
    |
    | By default the scrapers refuse URLs whose host is internal, loopback,
    | link-local or otherwise reserved (SSRF protection). Set this to true only
    | if you track products on a host in your own network and trust every user.
    |
    */
    'allow_private_scrape_hosts' => (bool) env('SCRAPER_ALLOW_PRIVATE_HOSTS', false),

    /*
    |--------------------------------------------------------------------------
    | Meta extraction (POST /api/meta-extraction).
    |--------------------------------------------------------------------------
    |
    | budget_seconds is the wall-clock ceiling for one request, covering the scrape,
    | any browser re-scrape and the AI healing agent. It is published to clients as
    | limits.meta_extraction_timeout_seconds in /api/client-config so they can set
    | their own abort from it rather than hardcoding a guess.
    |
    | heal_floor_seconds is the least remaining budget worth starting healing with.
    | Below it healing is skipped outright, since an agent run that gets cut off
    | costs the user the wait without any chance of a better answer.
    |
    */
    'meta_extraction' => [
        'budget_seconds' => (int) env('META_EXTRACTION_BUDGET_SECONDS', 25),
        'heal_floor_seconds' => (int) env('META_EXTRACTION_HEAL_FLOOR_SECONDS', 5),
    ],

    /*
    |--------------------------------------------------------------------------
    | AI provider circuit breaker.
    |--------------------------------------------------------------------------
    |
    | After this many consecutive failures a provider is treated as unavailable for
    | the cooldown, and callers working to a deadline skip it instead of paying the
    | timeout again. The cooldown doubles as the window: failures spread more thinly
    | than this never accumulate. Any success closes the breaker immediately.
    |
    */
    'ai_provider_breaker' => [
        'failure_threshold' => (int) env('AI_PROVIDER_FAILURE_THRESHOLD', 3),
        'cooldown_seconds' => (int) env('AI_PROVIDER_COOLDOWN_SECONDS', 300),
    ],

    /*
    |--------------------------------------------------------------------------
    | Strategies to attempt for auto store creation.
    |
    | For each strategy, you can specify a selector and/or regex to attempt to
    | extract the data from the page. Selectors will be attempted first
    | with the first working match being used to create the store.
    |--------------------------------------------------------------------------
    */
    'auto_create_store_strategies' => [
        'title' => [
            ScraperStrategyType::SchemaOrg->value => [],
            ScraperStrategyType::Selector->value => [
                'meta[property="og:title"]|content',
                'title',
                'h1',
            ],
            ScraperStrategyType::xPath->value => [],
            ScraperStrategyType::Regex->value => [],
        ],
        'price' => [
            ScraperStrategyType::SchemaOrg->value => [],
            ScraperStrategyType::Selector->value => [
                'meta[property="product:price:amount"]|content',
                'meta[property="og:price:amount"]|content',
                '.a-price .a-offscreen',            // Amazon
                '[itemProp="price"]|content',
                '.price',
                '.product-price, .product-price-value',
                '[class^="price"]',
                '[class*="price"]',
            ],
            ScraperStrategyType::xPath->value => [],
            ScraperStrategyType::Regex->value => [
                '~\"price\"\:\s?\"(.*?)\"~',                       // Something that looks like a price, in a json object, eg "price": "99.99"
                '~\"price\"\:\s?(\d[\d,]*(?:\.\d{1,2})?)~',           // Unquoted price in a json object, eg "price": 99.99
                '~>\$([\d,]+(\.\d{2})?)<~',                         // Something that looks like a price, in a tag, eg >$99.99< or >$3,924.80<
                '~\$([\d,]+(\.\d{2})?)~',                           // Something that looks like a price, not in a tag
                '~₹\s*(\d[\d,]*(?:\.\d{2})?)~',                     // Indian Rupee: ₹99.00 or ₹1,999
                '~(?<![A-Za-z0-9])Rs\.?\s*(\d[\d,]*(?:\.\d{2})?)~',    // Indian Rupee: Rs.99.00 or Rs 1,999
                '~\bINR\s*(\d[\d,]*(?:\.\d{2})?)~',                  // Indian Rupee: INR 99.00
                // Ukrainian hryvnia. An HTML tag can separate the number and the currency.
                '~(?<![\d.,;])((?:\d{1,3}(?:(?:[ \x{A0}\x{202F}\x{2009}]|&nbsp;|&thinsp;)\d{3})+|\d+)(?:[.,]\d{1,2})?)(?:\s|&nbsp;|<[^<>]*>)*+(?:₴|грн|UAH\b)~iu', // 1 299 ₴, 1299.50 грн or 1 299 <span>UAH</span>
                '~₴(?:\s|&nbsp;|<[^<>]*>)*+((?:\d{1,3}(?:(?:[ \x{A0}\x{202F}\x{2009}]|&nbsp;|&thinsp;)\d{3})+|\d+)(?:[.,]\d{1,2})?)~u', // ₴1 299
            ],
        ],
        'image' => [
            ScraperStrategyType::SchemaOrg->value => [],
            ScraperStrategyType::Selector->value => [
                'meta[property="og:image"]|content',
                'meta[property="og:image:secure_url"]|content',
            ],
            ScraperStrategyType::xPath->value => [],
            ScraperStrategyType::Regex->value => [
                '~\"(?:large|hiRes)\":\"(https?://[^\"]+)\"~', // Amazon, "hiRes" is null on small images
                '~\"image\"\:\s?\"(.*?\.jpg)\"~',   // Something that looks like an image, in a json object, eg "price": "99.99"
                '~\"image\"\:\s?\"(.*?\.png)\"~',   // Something that looks like an image, in a json object, eg "price": "99.99"
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Stores with section subdomains
    |--------------------------------------------------------------------------
    |
    | These stores use subdomains for their sections, eg hard.rozetka.com.ua. All of them
    | belong to the store with the main domain.
    |
    */
    'domains_with_sections' => ['rozetka.com.ua'],

    /*
    |--------------------------------------------------------------------------
    | Old prices from the Internet Archive.
    |--------------------------------------------------------------------------
    |
    | The "Import old prices" action reads old copies of each listing's page.
    | It stays gentle: a few copies a listing, a pause between requests, and
    | it stops at the first "too many requests" answer.
    |
    */
    'archive_import' => [
        'cdx_url' => 'https://web.archive.org/cdx/search/cdx',
        'copy_url' => 'https://web.archive.org/web/{timestamp}id_/{url}',
        'days' => 365,
        'max_copies' => 30,
        'pause_seconds' => 5,
        'timeout_seconds' => 30,
        'user_agent' => 'PriceBuddy (self-hosted price tracker; old price import)',
    ],
];
