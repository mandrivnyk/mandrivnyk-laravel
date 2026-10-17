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
