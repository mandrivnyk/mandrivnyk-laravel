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
