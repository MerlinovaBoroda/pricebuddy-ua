<?php

/**
 * Product lists (sitemaps) that stores publish for bots. They are used to find a tracked
 * product in other stores, because most stores do not allow bots on their search pages.
 *
 * Keyed by the store domain, so a store that a user already has needs no new settings:
 *  - index: the sitemap index.
 *  - files: regex for the files of the index that list products.
 *  - links: regex for the product links in these files.
 *  - replace: optional [search, replacement], for the link of the Ukrainian page.
 */
return [
    // Days before a list is downloaded again.
    'max_age_days' => 7,

    // Seconds between two files of one store.
    'pause_seconds' => 2,

    'stores' => [
        'telemart.ua' => [
            'index' => 'https://telemart.ua/sitemap.xml',
            'files' => '~/sitemap-product[^/]*\.xml~',
            'links' => '~^https://telemart\.ua/products/~',
            'replace' => ['https://telemart.ua/products/', 'https://telemart.ua/ua/products/'],
        ],
        'ktc.ua' => [
            'index' => 'https://ktc.ua/sitemaps___KTC__all/sitemap.xml',
            'files' => '~/sitemap\d+\.xml~',
            'links' => '~^https://ktc\.ua/goods/~',
        ],
        'stls.store' => [
            'index' => 'https://stls.store/sitemap.xml',
            'files' => '~/sitemap-products-\d+\.xml~',
            'links' => '~^https://stls\.store/(?!uk/)~',
            'replace' => ['https://stls.store/', 'https://stls.store/uk/'],
        ],
        'citrus.ua' => [
            'index' => 'https://citrus.ua/sitemap.xml',
            'files' => '~/sitemap-products-\d+\.xml~',
            'links' => '~^https://citrus\.ua/(?!ru/)~',
        ],
        'www.foxtrot.com.ua' => [
            'index' => 'https://www.foxtrot.com.ua/sitemap.xml',
            'files' => '~/sitemap_(?!main|brands|filters|portals|tags|otzyvy|poslugy|holidays|black)~',
            'links' => '~^https://www\.foxtrot\.com\.ua/uk/shop/.+\.html$~',
        ],
        'allo.ua' => [
            'index' => 'https://allo.ua/ua-sitemap.xml',
            'files' => '~/products/~',
            'links' => '~^https://allo\.ua/ua/~',
        ],
        'epicentrk.ua' => [
            'index' => 'https://epicentrk.ua/upload/sitemap/new/products_ep/products_main_ua.xml',
            'files' => '~products_main_ua_\d+\.xml~',
            'links' => '~^https://epicentrk\.ua/ua/shop/~',
        ],
    ],
];
