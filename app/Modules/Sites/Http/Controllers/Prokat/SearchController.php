<?php

namespace App\Modules\Sites\Http\Controllers\Prokat;

use App\Modules\Sites\Catalogue\ProductCards;
use App\Modules\Sites\Catalogue\ProductSearch;
use App\Modules\Sites\Support\PageLinks;
use App\Modules\Sites\Support\StorefrontUrl;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `/search/?query=...` (P-453): the products a word of the visitor names, see {@see ProductSearch} for what is searched.
 *
 * **Production's page, as measured on 2026-10-24:** h1 `За запитом "<q>"`, title `<q> — <the shop's title>`, an empty
 * list says "Не знайдено жодного товару.", `noindex,follow`, the canonical and the hreflang pair name `/search/` with NO
 * query, and the language switch keeps the query. All of that is kept. The list is the same card as everywhere.
 *
 * **Departures:** an empty query is a page that asks for a word (production prints a title that begins with a dash
 * and a heading of two quotes); the list is paged like a category's (`?page=N`), where production prints it whole.
 * The page is not in the sitemap (SitemapController lists only catalogue records and pages) and not in robots.txt
 * (production's is silent about it, too): `noindex` is the rule, as the brief says.
 *
 * Reads nothing about the park's stock or bookings (ADR 0010). No session: a search is a catalogue page.
 */
class SearchController extends StorefrontController
{
    public function __invoke(Request $request): Response
    {
        $locale = app()->getLocale();
        // `?query[]=x` is no word: it is read as an empty query rather than made into a 500.
        $asked = $request->query('query', '');
        $query = is_string($asked) ? trim($asked) : '';
        $words = ProductSearch::words($query);

        $ids = ProductSearch::ids($words, $locale);
        $perPage = max(1, (int) config('sites.prokat.per_page'));
        $pages = (int) ceil($ids->count() / $perPage);
        $number = $request->query('page', 1);
        $page = max(1, is_scalar($number) ? (int) $number : 1);
        $onPage = $ids->slice(($page - 1) * $perPage, $perPage)->values();

        $shown = implode(' ', $words);
        $base = StorefrontUrl::path($locale, 'search');
        $paths = StorefrontUrl::inEveryLocale('search');
        $root = $request->getSchemeAndHttpHost();
        $tail = $shown === '' ? '' : '?'.http_build_query(['query' => $shown]);

        return $this->pageAt($request, 'sites.prokat.search', $paths, [
            'shown' => $shown,
            'metaTitle' => $shown === '' ? __('sites.search.title_empty') : __('sites.search.title', ['query' => $shown]),
            'products' => ProductCards::of($onPage, $locale),
            'found' => $ids->count(),
            'pageLinks' => PageLinks::for($pages, $page, $base, $shown === '' ? [] : ['query' => $shown]),
            'noindex' => 'noindex,follow',
            'switch' => array_map(static fn (string $path) => $root.$path.$tail, $paths),
        ]);
    }
}
