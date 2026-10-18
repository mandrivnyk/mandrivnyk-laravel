<?php

namespace App\Modules\Sites\Http\Controllers\Prokat;

use App\Modules\Sites\Catalogue\ProductCards;
use App\Modules\Sites\Catalogue\TagListing;
use App\Modules\Sites\Seo\NoindexRule;
use App\Modules\Sites\Seo\PageMeta;
use App\Modules\Sites\Support\PageLinks;
use App\Modules\Sites\Support\StorefrontUrl;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `/tag/<name>/` (P-344): the products that carry a tag, as production prints them.
 *
 * **Sources (the tree, ADR 0034 - the snapshot has 0 tag pages):** the address `tag/<tag>/` is
 * `wa-apps/shop/lib/config/routing.php` lines 21, 74 and 131; the page is `shopFrontendTag.action.php`
 * (404 when the list is empty - see the legacy bug below; sorting off; title and description by
 * language, see {@see PageMeta::tag()}); the template is the theme's `search.html`, so the list is the same
 * card as everywhere ({@see ProductCards}); `noindex,follow` is the theme's `head.html` lines 6-8
 * ({@see NoindexRule}).
 *
 * **Deliberate departures - do not "fix" them back:**
 *  - the tag links on the PRODUCT page are new. Production prints them as plain text
 *    (`themes/supreme/product.html` line 203: `<span>{$t|escape}</span>`), so before P-344 a tag had a page nobody could reach;
 *  - the address is the name in the page's language (`/tag/<uk>/`, `/ru/tag/<ru>/`): our tags have no slug, and
 *    the one tag with no Ukrainian name has no Ukrainian address (the product page prints it as text there);
 *  - a letter-case variant of the name answers 301 to the stored spelling, as slugs do (CatalogueRecordController).
 *
 * Reads nothing about the park's stock or bookings (ADR 0010). No session: a tag page is a catalogue page.
 */
class TagController extends StorefrontController
{
    public function __invoke(Request $request, string $tag): Response|RedirectResponse
    {
        // P-345: 25 old tag names go to a category with a 301, as in legacy where `frontend_search` runs inside
        // this page, before it prints. FIRST, and before the lookup: the names are the old Russian ones, which
        // under the Ukrainian address are no tag of ours. A category that is not active falls through to the page.
        $retired = RetiredTagAddressController::forTag($request, $tag);
        if ($retired !== null) {
            return $retired;
        }

        $locale = app()->getLocale();
        $record = TagListing::find($locale, $tag);
        if ($record === null) {
            return NotFoundController::response($request);
        }

        $names = TagListing::names($record);
        $name = $names[$locale];
        if ($name !== $tag) {
            $query = $request->getQueryString();

            return redirect()->to(
                $request->getSchemeAndHttpHost().StorefrontUrl::catalogue($locale, 'tag', $name).($query !== null ? '?'.$query : ''),
                301,
            );
        }

        $ids = (new TagListing($record))->productIds();
        // LEGACY BUG, ported as it runs: the action means "404 only when the list is empty AND the tag does not exist", but
        // `doesTagExist()` returns nothing (null) for a tag that exists, so `!null` is true and an empty list is always a 404.
        // Nothing links to such a page (its products are all unpublished). Reported on P-344, not corrected.
        if ($ids->isEmpty()) {
            return NotFoundController::response($request);
        }
        $perPage = max(1, (int) config('sites.prokat.per_page'));
        $pages = (int) ceil($ids->count() / $perPage);

        $asked = $request->query('page', 1);
        $page = max(1, is_scalar($asked) ? (int) $asked : 1);
        // Legacy has no redirect for a tag page past the last one (that is `frontend_category`'s): it is an empty list.
        $onPage = $ids->slice(($page - 1) * $perPage, $perPage)->values();
        $meta = PageMeta::tag($locale, $name, $page);

        $paths = [];
        foreach (array_keys($names) as $language) {
            // No `?page=N` here, unlike the category: the theme puts that suffix into the canonical and into every
            // hreflang only when `$action == 'category'` (`wa-data/public/site/themes/supreme/index.head.html`
            // lines 102-112), so page two of a tag names page one as its canonical. The ` - storinka N` of the
            // TITLE is a different rule and does belong here: it lives in the tag action itself, see PageMeta::tag().
            $paths[$language] = StorefrontUrl::catalogue($language, 'tag', $names[$language]);
        }
        // Both languages or none: `x-default` is the Ukrainian address, which the tag without a Ukrainian name lacks.
        $bothLanguages = count($paths) === count((array) config('sites.locales'));

        return $this->pageAt($request, 'sites.prokat.tag', $paths, [
            'name' => $name,
            'metaTitle' => $meta['title'],
            'metaDescription' => $meta['description'],
            'products' => ProductCards::of($onPage, $locale),
            'pageLinks' => PageLinks::for($pages, $page, StorefrontUrl::catalogue($locale, 'tag', $name), $request->query->all()),
            'noindex' => NoindexRule::for($request->getPathInfo()),
        ], $bothLanguages);
    }
}
