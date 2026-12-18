<?php

namespace App\Modules\Sites\Http\Controllers\Prokat;

use App\Modules\Content\Models\StaticPageTranslation;
use App\Modules\Sites\Seo\PageMeta;
use App\Modules\Sites\Seo\StaticPageJsonLd;
use App\Modules\Sites\Support\ContentLocale;
use App\Modules\Sites\Support\StorefrontUrl;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `/<slug>/` and `/ru/<slug>/` (P-312): a static page of the shop (contacts, delivery, FAQ ...).
 *
 * **The slug belongs to the language.** `kontakti/` and `contact/` are one page (P-308, ADR 0009
 * departure): the prefix says which language is asked, and the slug is looked up among the
 * translations of that language only. A Russian address is never built from the Ukrainian slug,
 * and a page with no Russian translation (`privacy-policy/`) has no Russian address: `/ru/privacy-policy/`
 * is a 404, and the language switch and `hreflang` list only the languages that exist.
 *
 * **A hidden page is a 404.** Legacy's `waPageModel::get()` returns nothing for `status = 0`
 * (unless the admin's `?preview=` hash is given - not ported, there is no admin preview on the
 * storefront), and the routing only matches `status = 1`. The snapshot is silent about the four
 * hidden addresses: it was built from the sitemap, and "absent" there means "not in the sitemap",
 * not "answers 404". The answer comes from the legacy code, not from the snapshot.
 *
 * The slug column is `utf8mb4_uca1400_ai_ci`, so the lookup is blind to case; the requested slug is
 * then compared with the stored one byte for byte and a different spelling answers 301 to the
 * stored one - the same rule as for products and categories ({@see CatalogueRecordController}).
 *
 * **Title and description (P-346)** are the page's own, else the `page` mask ({@see PageMeta::staticPage()}).
 *
 * **Structured data (P-360)** is the organisation block of the shop, the same as on the category, and on a page
 * that holds a FAQ the `FAQPage` made from its questions ({@see StaticPageJsonLd}).
 *
 * The text is printed as stored. The one thing done to it is legacy's theme rule (`page.html`):
 * the page name is the only `<h1>`, so an `<h1>` inside the text becomes `<h2>`.
 */
class StaticPageController extends StorefrontController
{
    public function __invoke(Request $request, string $slug): Response|RedirectResponse
    {
        $locale = app()->getLocale();

        // Stored with the trailing slash (`contact/`); the router hands over the slug without it.
        //
        // P-676: a borrowing language (de, en) has no page of its own, and the ADDRESS of a static
        // page belongs to its language (P-312: `kontakti/` and `contact/` are one page), so it is
        // looked up in the chain - its own slug first, then the default language's. That is what
        // makes `/de/kontakti` answer at all, with Ukrainian words, instead of 404.
        $translation = null;
        foreach (ContentLocale::chain($locale) as $candidate) {
            $translation = StaticPageTranslation::query()
                ->where('locale', $candidate)
                ->where('slug', $slug.'/')
                ->whereHas('page', fn ($page) => $page->where('is_published', true))
                ->first();

            if ($translation !== null) {
                break;
            }
        }

        if ($translation === null) {
            return NotFoundController::response($request);
        }

        $stored = rtrim($translation->slug, '/');
        if ($stored !== $slug) {
            $query = $request->getQueryString();

            return redirect()->to(
                $request->getSchemeAndHttpHost().StorefrontUrl::path($locale, $stored).($query !== null ? '?'.$query : ''),
                301,
            );
        }

        // P-677: the languages this page really exists in - every served one with a row of its own,
        // including de and en when somebody has written them. The row found above may belong to the
        // default language (the chain), and then this language is simply not among them.
        $paths = [];
        foreach (ContentLocale::served() as $other) {
            $own = $other === $translation->locale ? $translation : $translation->page->translations()->where('locale', $other)->first();
            if ($own !== null && trim((string) $own->name) !== '') {
                $paths[$other] = StorefrontUrl::path($other, rtrim($own->slug, '/'));
            }
        }

        $meta = PageMeta::staticPage($locale, $translation->name, $translation->title, $translation->description);

        return $this->pageAt($request, 'sites.prokat.static-page', $paths, [
            'name' => $translation->name,
            'title' => $meta['title'],
            'description' => $meta['description'],
            'content' => preg_replace(['~<h1([^>]*)>~i', '~</h1>~i'], ['<h2$1>', '</h2>'], $translation->content),
            'jsonLd' => StaticPageJsonLd::blocks($request->getSchemeAndHttpHost(), $translation->content),
        ]);
    }
}
