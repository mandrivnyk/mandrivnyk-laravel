<?php

namespace App\Modules\Sites\Support;

use App\Modules\Content\Models\StaticPageTranslation;

/**
 * P-583: the information pages of the storefront - the strip above the header, and the footer's own column (P-584).
 * ONE list, so the two places cannot drift apart; the order is the live site's own `#topnav` (read 2026-11-01).
 *
 * P-597: the set is the OWNER's and lives in the admin - the flag `in_info_strip` on the page, in the order of
 * `sort`, which is the order the list of pages already has. It used to be a list of `legacy_id` in
 * `config('sites.prokat.info_pages')`; that key is gone, and the migration of 2026-11-02 seeded the flag from it so
 * that nothing moved until the owner moved it. Reading the flag rather than a config is what makes «switch it on and
 * it appears» true without a deploy.
 *
 * What is asked for and what the storefront can really show are two different things, so this class answers only
 * with what EXISTS:
 *
 *  - a hidden page drops out (the page's own route answers 404 for it, so a link would lead nowhere);
 *  - a page with no translation in this language drops out (`privacy-policy` has no Russian one; its Russian
 *    address does not exist either, and the language switch leaves it out for the same reason);
 *  - a page whose flag is off is not shown, even though it exists: the SET is the owner's, not the table's.
 *
 * Nothing is invented: a name comes from the page's own translation, an address from {@see StorefrontUrl}.
 */
final class InfoPages
{
    /**
     * @return list<array{name: string, url: string, slug: string}> in the order of the list of pages
     */
    public static function links(string $locale): array
    {
        // Asked of the data on every call and never memoised: a page the owner publishes, hides, renames or takes
        // out of the strip must show on the NEXT page view, not after a restart. One small query a place (the strip
        // and the footer ask once each) is the price, and a memo that outlives one request is how a test - and a
        // queue worker - sees a list that is no longer true.
        $rows = StaticPageTranslation::query()
            ->where('locale', $locale)
            ->whereHas('page', fn ($q) => $q->where('is_published', true)->where('in_info_strip', true))
            // The owner's order, and `id` after it so that two pages he has not ordered still come out the same way
            // twice running - a list whose order depends on the database's mood is a list nobody can check.
            ->join('static_pages', 'static_pages.id', '=', 'static_page_translations.static_page_id')
            ->orderBy('static_pages.sort')
            ->orderBy('static_pages.id')
            ->get(['static_page_translations.slug', 'static_page_translations.name']);

        $links = [];
        foreach ($rows as $row) {
            if (trim((string) $row->name) === '' || trim((string) $row->slug) === '') {
                continue;
            }
            $links[] = [
                'name' => (string) $row->name,
                'slug' => (string) $row->slug,
                'url' => StorefrontUrl::path($locale, (string) $row->slug),
            ];
        }

        return $links;
    }
}
