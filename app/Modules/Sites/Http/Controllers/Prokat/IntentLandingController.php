<?php

namespace App\Modules\Sites\Http\Controllers\Prokat;

use App\Modules\Sites\Catalogue\IntentLandingKits;
use App\Modules\Sites\Support\ContentLocale;
use App\Modules\Sites\Support\StorefrontUrl;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * P-321: the three intent landings (legacy step 18 of the SEO plan) - kits for a hike, weekend and
 * 3-5-7 day terms, gear for groups - at an address of their own in each language
 * (`config('sites.landings')`, registered once per language and kind in `routes/prokat.php`).
 *
 * **The texts are legacy's** (`lang/<locale>/landings.php`); the page's `<h1>` is the SQL `name`, the
 * `<title>` its `title`, and the meta description its `description` - three different things.
 * **The prices are the tariffs'** ({@see IntentLandingKits}); the template holds no amount.
 * The pair of a landing is the same kind in the other language; the pages are in no menu.
 *
 * Nothing here reads the park's stock, the fleet or the bookings (ADR 0010).
 */
class IntentLandingController extends StorefrontController
{
    /** Terms of a kit: legacy `rentalKit($items, [2, 3, 5, 7])`; of the terms table: `[1, 2, 3, 5, 7, 14]`. */
    private const KIT_DAYS = [2, 3, 5, 7];

    private const TABLE_DAYS = [1, 2, 3, 5, 7, 14];

    /** The model the terms page's example sentence is about (legacy: `$seo_il_calc.products[356]`). */
    private const SAMPLE_LEGACY_ID = 356;

    public function __invoke(Request $request, string $kind): Response
    {
        $locale = app()->getLocale();
        $page = (array) config("sites.landings.pages.{$kind}");
        $texts = (array) __('landings.pages.'.$kind);

        // P-676: the alternates are the languages with pages of their own. A borrowing language (de,
        // en) has no slug of its own here - it answers at the default language's address - and is
        // not advertised as a version of this page.
        $paths = [];
        foreach (ContentLocale::withOwnPages() as $other) {
            $paths[$other] = StorefrontUrl::path($other, (string) $page['slug'][$other]);
        }

        $ids = [];
        foreach ($page['kits'] as $items) {
            array_push($ids, ...array_keys($items));
        }
        $pricer = new IntentLandingKits($locale, array_values(array_unique($ids)));

        $data = [
            'kind' => $kind,
            'title' => $texts['title'],
            'description' => $texts['description'],
            'heading' => $texts['name'],
            'texts' => $texts,
            'links' => $this->links($locale),
        ];

        if ($kind === 'terms') {
            $table = $pricer->price($page['kits'][0], self::TABLE_DAYS);
            $sample = $table['products'][self::SAMPLE_LEGACY_ID] ?? null;
            $data += ['table' => $table, 'sample' => $sample, 'kits' => []];
        } else {
            $data['kits'] = [];
            foreach ($page['kits'] as $index => $items) {
                $data['kits'][] = ['title' => $texts['kits'][$index]['title'], 'note' => $texts['kits'][$index]['note']] + $pricer->price($items, self::KIT_DAYS);
            }
        }

        return $this->pageAt($request, 'sites.prokat.landing', $paths, $data);
    }

    /**
     * P-676: the slugs the body links to belong to a language, and a borrowing one (de, en) has
     * none - it links to the default language's addresses, under its OWN prefix, which is where
     * those pages answer for it ({@see ContentLocale}).
     *
     * @return array<string, string> the addresses the body links to, in the page's language
     */
    private function links(string $locale): array
    {
        $slugsOf = ContentLocale::borrows($locale) ? ContentLocale::default() : $locale;
        $own = (array) config("sites.landings.links.{$slugsOf}");
        $categories = (array) config('sites.landings.categories');
        $links = [
            'rules' => StorefrontUrl::path($locale, $own['rules']),
            'delivery' => StorefrontUrl::path($locale, $own['delivery']),
            'faq' => StorefrontUrl::path($locale, $own['faq']),
            'autumn' => StorefrontUrl::blog($slugsOf, $own['autumn']),
            'winter' => StorefrontUrl::blog($slugsOf, $own['winter']),
            'bags' => StorefrontUrl::catalogue($locale, 'category', $categories['sleeping_bags']),
            'backpacks' => StorefrontUrl::catalogue($locale, 'category', $categories['backpacks']),
            'catalogue' => StorefrontUrl::catalogue($locale, 'category', $categories['catalogue']),
        ];
        foreach (array_keys((array) config('sites.landings.pages')) as $kind) {
            $links[$kind] = StorefrontUrl::path($locale, (string) config("sites.landings.pages.{$kind}.slug.{$slugsOf}"));
        }

        return $links;
    }
}
