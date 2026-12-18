<?php

/**
 * P-671 (ADR 0041): which languages this application knows, in one place.
 *
 * Until this file the sets were spelled as literals: the panel's language as a constant in
 * `SetAdminLocale`, the default in `config/sites.php`, the content languages nowhere at all -
 * they were simply whatever `catalogue_*_translations` happened to hold.
 *
 * `content`  - the languages a translation row may be written in. The schema is locale-agnostic
 *              (every translation table is keyed by `(entity_id, locale)`), so this is a
 *              declaration, not a constraint: `de` and `en` are KNOWN here and still EMPTY in the
 *              data. Filling them is P-678; the screen that counts the gaps is P-675.
 * `admin`    - the interface languages of the panel (ADR 0041 revises P-97's single language). The
 *              switch itself is P-672; until then every request stays on `default`.
 * `default`  - the language of both when nothing else is chosen. Ukrainian, and by law not less
 *              than any other (P-677 keeps that true for the storefront's meta).
 *
 * WHAT THIS FILE DOES NOT DECIDE: which languages the STOREFRONT serves, and under which URL
 * prefix. That is `config('sites.locales')` - a map of language to prefix - and `routes/prokat.php`
 * registers one copy of every route per entry in it. Adding `de` and `en` there is P-676 and would
 * publish addresses this card must not publish, so the two lists are deliberately separate while
 * the served set is smaller than the declared one. `LocaleSetsTest` holds the served set to a
 * subset of `content`, so a prefix for an undeclared language cannot appear.
 */
return [
    'default' => 'uk',

    'content' => ['uk', 'ru', 'de', 'en'],

    'admin' => ['uk', 'en', 'de'],

    /*
     * P-676: the served languages that READ the default language's text where they have none of
     * their own - the owner's decision of 18.12. `/de/<slug>` answers 200 with Ukrainian words
     * rather than 404 with nothing.
     *
     * It is a named exception to ADR 0009 («a missing translation is never invented from another
     * language»), scoped to these two and to the storefront. It is NOT a licence to advertise
     * them: hreflang, the language switcher and the sitemap list only the languages with their
     * own pages ({@see \App\Modules\Sites\Support\ContentLocale}). It ends by itself when
     * P-678 writes the texts - no code changes, the rows simply start being found.
     */
    'borrow_default' => ['de', 'en'],
];
