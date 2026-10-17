<?php

/**
 * P-304: the two storefronts and their language scheme.
 *
 * The host is what a request's `Host` must be for the storefront routes to answer; the admin
 * and the rest of the application stay on whatever host they already use.
 *
 * `locales` maps a language to its URL prefix (ADR 0009): Ukrainian is the root (empty prefix),
 * Russian lives under `/ru/`. The slug of a product or a category is the same in both.
 */
return [
    'prokat' => [
        'host' => env('SITE_PROKAT_HOST', 'prokat.mandrivnyk.test'),

        // P-305: products on one page of a category. Legacy: `products_per_page` = 30 in
        // wa-config/apps/shop/config.php. Its `products_per_page` cookie (a visitor's own choice,
        // set by the theme's selector) is not ported.
        'per_page' => 30,

        /*
         * P-303 (docs/migration/14-storefront-page-set.md, 14.8): the two empty categories legacy
         * closes by hand. They are active in our data, because they carry the address the 301
         * leaves from, so the rule "active with active ancestors" would serve them as pages: a
         * list of two slugs, not a flag. Each answers 301 to its parent.
         */
        'closed_categories' => [
            'arenda-odezhdy-dlya-lyzh-i-snouborda-Kiev',
            'prokat-ledorubov-Kiev',
        ],

        /*
         * P-311: five used-gear ("bu") categories legacy publishes with no products (shop_category
         * 95-99, under the unpublished 94). Our data has none of them - and must not, since the
         * parent 94 is unpublished and a row under it would add live addresses the snapshot lacks -
         * so they are a named list of slugs, not rows. Each answers 301 to the root of the rental
         * site (legacy 63), in the language asked: the owner's decision of 2026-10-17. Matched
         * byte for byte; any other spelling is a 404.
         */
        'retired_categories' => [
            'palatka-bu-Kiev',
            'ryukzaki-bu-Kiev',
            'spalniki-bu-Kiev',
            'snegostupy-bu-Kiev',
            'lyzhi-bu-Kiev',
        ],
        'retired_categories_target' => 'prokat-turisticheskogo-snaryazheniya-Kiev',

        /*
         * P-307: the price table's settings. Legacy keeps them in the plugin's settings, which are
         * not carried over; these are the production values (dump of 2026-09-14, `price_table_*`):
         * no table on the root category (legacy id 63) - the one `price_table_excluded_categories`
         * names; none under `minimum_products`; a header row every `repeat_header_every` products;
         * the "expand" button only above the minimum.
         */
        'price_table' => [
            'excluded_categories' => ['prokat-turisticheskogo-snaryazheniya-Kiev'],
            'minimum_products' => 4,
            'repeat_header_every' => 8,
        ],
    ],

    /*
     * P-320: the two blogs. A blog has ONE language and lives at its own root address WITHOUT the
     * language prefix - the Russian one at `/news/` too, not under `/ru/` (the snapshot has no
     * blog address under `/ru/` at all; a departure from ADR 0009). So the language of a blog page
     * comes from the route, which `routes/prokat.php` registers once per entry here: language =>
     * the first path segment (legacy's `wa-config/routing.php`: `news/*` and
     * `turistichniy-prokat-mandrivnyk/*`) and the slug of the blog row.
     */
    'blogs' => [
        'uk' => ['path' => 'turistichniy-prokat-mandrivnyk', 'blog' => 'turistichniy-prokat-mandrivnyk'],
        'ru' => ['path' => 'news', 'blog' => 'ekipirovochnyy-tsentr-mandrivnyk'],
    ],

    'default_locale' => 'uk',

    /*
     * First path segments that never belong to the storefront: the admin panel, Livewire, the
     * health check and the like. While the admin shares the storefront's host (dev: APP_URL is
     * the prokat host) the storefront's catch-all 404 must not swallow their unknown addresses.
     */
    'reserved_prefixes' => ['admin', 'livewire', 'filament', 'up', 'dev-login', 'storage', 'build', 'vendor'],

    'locales' => [
        'uk' => '',
        'ru' => 'ru',
    ],
];
