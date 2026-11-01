<?php

namespace App\Modules\Sites\Support;

use App\Modules\Content\Models\StaticPageTranslation;

/**
 * P-583: the information pages of the storefront - the strip above the header, and the footer's own column (P-584).
 * ONE list, so the two places cannot drift apart; the order is the live site's own `#topnav` (read 2026-11-01).
 *
 * The set is named in `config('sites.prokat.info_pages')` by `legacy_id`, not by slug: a slug belongs to its
 * language (P-312 - `kontakti/` and `contact/` are the same page), and the id does not. What the config asks for and
 * what the storefront can really show are two different things, so this class answers only with what EXISTS:
 *
 *  - a hidden page drops out (the page's own route answers 404 for it, so a link would lead nowhere);
 *  - a page with no translation in this language drops out (`privacy-policy` has no Russian one; its Russian
 *    address does not exist either, and the language switch leaves it out for the same reason);
 *  - a page the config does not name is not shown, even if it exists: the SET is the owner's, not the table's.
 *
 * Nothing is invented: a name comes from the page's own translation, an address from {@see StorefrontUrl}.
 */
final class InfoPages
{
    /**
     * @return list<array{name: string, url: string, slug: string}> in the order the config names
     */
    public static function links(string $locale): array
    {
        /** @var list<int> $wanted */
        $wanted = array_values(array_map('intval', (array) config('sites.prokat.info_pages')));
        if ($wanted === []) {
            return [];
        }

        // Asked of the data on every call and never memoised: a page the owner publishes, hides or renames must show
        // on the NEXT page view, not after a restart. Two small queries a page (the strip and the footer ask once
        // each) is the price, and a memo that outlives one request is how a test - and a queue worker - sees a list
        // that is no longer true.

        $rows = StaticPageTranslation::query()
            ->where('locale', $locale)
            ->whereHas('page', fn ($q) => $q->where('is_published', true)->whereIn('legacy_id', $wanted))
            ->with('page:id,legacy_id')
            ->get(['id', 'static_page_id', 'locale', 'slug', 'name'])
            ->keyBy(fn (StaticPageTranslation $t): int => (int) $t->page->legacy_id);

        $links = [];
        foreach ($wanted as $legacyId) {
            $row = $rows->get($legacyId);
            if ($row === null || trim((string) $row->name) === '' || trim((string) $row->slug) === '') {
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
