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

        // P-451: the roots the side catalogue lists apart, at the bottom, as production does with the repair (slugs of catalogue_categories).
        // P-558: the repair has its own PLACE in the horizontal bar, the others keep the catalogue's order. Legacy orders its roots by nested-set `left_key`
        // (shop_category has no `sort`); measured 29.10 over the visible roots: 63 (1), 65 (83), 53 (93), 58 repair (111), 64 (113). The repair is made by a
        // seeder (P-462) with no `tree_order`, so the catalogue order puts it last; here it is put 4th (index 3), where legacy has it. The tree is not touched.
        'menu' => [
            'apart' => ['remont-turisticheskogo-snaryazheniya'],
            'bar_place' => ['remont-turisticheskogo-snaryazheniya' => 3],
        ],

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

        /*
         * P-583: the information pages of the strip above the header, and of the footer's own column
         * (P-584) - ONE set, said once. The order is the live site's own, read off its `#topnav` on
         * 2026-11-01; the keys are the pages' `legacy_id`, because a slug belongs to its language
         * (P-312: `kontakti/` and `contact/` are one page) and the id does not.
         *
         * 20 FAQ · 6 правила прокату · 2 доставка і оплата · 3 гарантія · 7 спорядження б/в ·
         * 8 про нас · 1 контакти · 22 політика конфіденційності (no Russian translation yet, so it
         * is simply absent from the Russian strip - the same rule the page's own route follows).
         * A page that is hidden, or missing a translation, drops out of the list by itself
         * ({@see \App\Modules\Sites\Support\InfoPages}).
         */
        /*
         * P-597: the set of information pages (the strip above the header, P-583, and the footer's column, P-584)
         * was a list of `legacy_id` here - [20, 6, 2, 3, 7, 8, 1, 22], the live site's own `#topnav` order. It is
         * the OWNER's now: the flag `in_info_strip` on the page, ordered by `sort`, both set in «Текстові сторінки».
         * The migration 2026_11_02_000001 seeded the flag from that very list, so nothing moved with the change.
         * Nothing reads a key of this name any more; putting one back would create a second source of the set.
         */

        /*
         * P-584: where «Відгуки про нас у Google» in the footer leads - the live site's own address, read off its
         * footer on 2026-11-01. Not under `sites.contacts`: that key is the messengers of the header and a guard
         * pins its two names (P-421).
         */
        'google_reviews' => 'https://maps.google.com/?cid=10385598911716003171',

        /*
         * P-326: the product sets of the home page, in the order of legacy's theme settings
         * (`homepage_productset1_*`, `homepage_productset2_*` in the live `theme.xml` of `supreme`; the
         * third is off). `slug` is the set's id in our collections (legacy `shop_set.id`), `limit` the
         * theme's `homepage_productset*_limit` (36; the template caps a set at 50). The FIRST set's id is
         * `bestsellers`, which is no set of production's database (it has `promo` and `123` only), so legacy
         * prints nothing for it and so do we: the entry stays because it is what the theme says, not because
         * it shows (P-332: and its Ukrainian heading does not exist, so that page could not print it anyway). The
         * headings are in `lang/<locale>/home.php`, under the same slug.
         */
        'home' => [
            'collections' => [
                ['slug' => 'bestsellers', 'limit' => 36],
                ['slug' => 'promo', 'limit' => 36],
            ],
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

    /*
     * P-421: the messengers of the shop, shown in the header of every page and in the landings' contact block
     * ({@see \App\Modules\Sites\Support\ShopContacts}). They are public links, not secrets, and the table
     * of settings does not hold them (it holds the phone only). Moved here from `landings.phone`: they are a
     * fact about the site, not about one group of pages.
     */
    'contacts' => ['viber' => '+380936008890', 'telegram' => 'https://t.me/artem_r19999'],

    /*
     * P-321: the three intent landings (legacy step 18 of the SEO plan, `tools/seo/intent-landings.sql`
     * and the theme's `seo-intent-landing.html`). Their texts (name, title, description, body) are in
     * `lang/<locale>/landings.php`; here are what is not text:
     *
     * - `slug`: the address in each language, `/<slug>/` and `/ru/<slug>/` (ADR 0009: a landing's
     *   slug differs by language, like a static page's). The key is the page's kind.
     * - `kits`: kit => product `legacy_id` => quantity, copied as they are from the theme (the owner's
     *   decision on the content; editing them in the admin is a card of its own). The Ukrainian and
     *   the Russian page hold the same kits, in the same order, and the titles and notes come
     *   from the lang file by that order. The terms page has one set, shown as a table.
     * - `pickup`: legacy `$wa->shop->prokatPickup().enabled`, a plugin setting we do not carry; the
     *   production value is 1 (dump of 2026-09-14, `shop.prokat` / `pickup_enabled`), so the
     *   sentences about pickup in Buča are shown.
     */
    'landings' => [
        'pickup' => true,
        'pages' => [
            'hike' => [
                'slug' => ['uk' => 'prokat-sporyadzhennya-dlya-pokhodu', 'ru' => 'prokat-snaryazheniya-dlya-pokhoda'],
                'kits' => [
                    [306 => 1, 476 => 1, 388 => 1, 474 => 1, 394 => 1],
                    [356 => 1, 476 => 2, 388 => 2, 474 => 2, 394 => 1, 458 => 1],
                    [490 => 1, 476 => 4, 388 => 4, 474 => 4, 393 => 1, 408 => 1],
                ],
            ],
            'terms' => [
                'slug' => ['uk' => 'prokat-na-vykhidni', 'ru' => 'prokat-na-vykhodnye'],
                'kits' => [
                    [356 => 1, 478 => 1, 490 => 1, 476 => 1, 388 => 1, 474 => 1, 299 => 1, 394 => 1],
                ],
            ],
            'groups' => [
                'slug' => ['uk' => 'prokat-sporyadzhennya-dlya-grup', 'ru' => 'prokat-snaryazheniya-dlya-grupp'],
                'kits' => [
                    [490 => 2, 356 => 1, 476 => 10, 388 => 10, 393 => 2, 408 => 1],
                ],
            ],
        ],
        // The other pages the landings link to, per language (legacy hard-codes them in the template).
        'links' => [
            'uk' => [
                'rules' => 'pravila-prokatu-ta-kompensatsya', 'delivery' => 'dostavka-ta-oplata', 'faq' => 'faq',
                'autumn' => 'shcho-vzyati-v-pokhd-u-karpati-voseni-2026--spisok-sporyadzhennya',
                'winter' => 'shcho-vzyati-v-zimoviy-pokhid-u-karpati-spisok-sporyadzhennya',
            ],
            'ru' => [
                'rules' => 'pravila-prokata-i-kompensatsiya', 'delivery' => 'dostavka-i-oplata', 'faq' => 'faq',
                'autumn' => 'chto-vzyat-v-pokhod-v-karpaty-osenyu-polnyy-spisok-snaryazheniya',
                'winter' => 'chto-vzyat-v-zimniy-pokhod-v-karpaty-spisok-snaryazheniya',
            ],
        ],
        // Legacy category slugs the "how to prepare" cards link to (case is significant, P-310).
        'categories' => [
            'sleeping_bags' => 'prokat-arenda-spalnikov-kiev',
            'backpacks' => 'arenda-prokat-ryukzakov-kiev',
            'catalogue' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        ],
    ],

    /*
     * First path segments that never belong to the storefront: the admin panel, Livewire, the
     * health check and the like. While the admin shares the storefront's host (dev: APP_URL is
     * the prokat host) the storefront's catch-all 404 must not swallow their unknown addresses.
     */
    'reserved_prefixes' => ['admin', 'livewire', 'filament', 'up', 'dev-login', 'storage', 'build', 'vendor'],

    /*
     * The language => URL prefix map of the storefront (ADR 0009); `routes/prokat.php` registers
     * one copy of every route per entry. P-676 added de and en: the root and `/ru/` are untouched,
     * and the two new ones borrow the default language's text until P-678 writes their own
     * ({@see \App\Modules\Sites\Support\ContentLocale}).
     */
    'locales' => [
        'uk' => '',
        'ru' => 'ru',
        'de' => 'de',
        'en' => 'en',
    ],
];
