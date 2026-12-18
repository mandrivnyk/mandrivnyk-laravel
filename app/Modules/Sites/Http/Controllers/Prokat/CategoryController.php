<?php

namespace App\Modules\Sites\Http\Controllers\Prokat;

use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Sites\Catalogue\CategoryFilter;
use App\Modules\Sites\Catalogue\CategoryListing;
use App\Modules\Sites\Catalogue\CategorySeo;
use App\Modules\Sites\Catalogue\CategoryTrail;
use App\Modules\Sites\Catalogue\ProductCards;
use App\Modules\Sites\Catalogue\RentalPriceTable;
use App\Modules\Sites\Seo\CatalogueJsonLd;
use App\Modules\Sites\Seo\PageMeta;
use App\Modules\Sites\Support\ContentLocale;
use App\Modules\Sites\Support\PageLinks;
use App\Modules\Sites\Support\SolarLinks;
use App\Modules\Sites\Support\StorefrontUrl;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Lang;

/**
 * `/category/<slug>/` (P-305). A category is served when it is active and so are all its
 * ancestors (docs/migration/14-storefront-page-set.md, 14.8; legacy's "published" is `is_active`
 * here), except the two closed empty ones, which answer 301 to their parent.
 *
 * The page lists the category's products (see {@see CategoryListing}), 30 to a page, the direct
 * subcategories with their pictures and the description. Deliberately reads nothing about the
 * park's stock or bookings - ADR 0010; `AvailabilityStaysBehindTheBackendTest` keeps it that way.
 *
 * **Paging, as production prints it.** `?page=N` (N >= 2) is a page of its own: the canonical
 * and every hreflang carry `?page=N`; the first page has no parameter. An address with any other
 * query string, `?page=1` included, is `noindex,follow`. A page past the last one answers 301
 * to the same address without `page` (legacy `shopProkatLegacyRedirect::isOutOfRangePage`).
 * The sources are the theme's `index.head.html` (the canonical and the robots rule) and
 * `shopProkat.plugin.php:832-848` (the redirect).
 *
 * **The filter (P-460, {@see CategoryFilter}).** A category with a filter list narrows its products by the query
 * (`?brand[]=12&ves[max]=3`). A narrowed address is the same page for a search engine: `noindex,follow` (the rule
 * above, which every query but a bare `page=N` already meets) and the canonical AND every hreflang of the
 * BASE category, with no `page` either - production's rule for a filtered address, and the only thing that keeps
 * the filter from making endless twins. The text blocks, the description and the rate table describe the whole
 * category, so a narrowed page does not print them.
 */
class CategoryController extends CatalogueRecordController
{
    protected const KIND = 'category';

    protected function visible(): Builder
    {
        return CatalogueCategory::query()->with('translations')->where('is_active', true);
    }

    /** P-311: the five productless "bu" categories that are not in our data answer 301 to the root. */
    protected function movedTo(string $slug): ?string
    {
        $to = (string) config('sites.prokat.retired_categories_target');

        return in_array($slug, (array) config('sites.prokat.retired_categories'), true)
            && $this->visible()->where('slug', $to)->exists() ? $to : null;
    }

    protected function intercept(Request $request, Model $record): Response|RedirectResponse|null
    {
        $parent = null;
        // The depth cap is a guard against a parent cycle, which the data never has.
        for ($node = $record, $depth = 0; $node->parent_id !== null; $node = $parent, $depth++) {
            $parent = CatalogueCategory::query()->find($node->parent_id);
            if ($parent === null || ! $parent->is_active || $depth > 20) {
                return NotFoundController::response($request);
            }
        }

        if (in_array($record->slug, CategoryListing::closedSlugs(), true)) {
            $parent = $record->parent_id === null ? null : CatalogueCategory::query()->find($record->parent_id);

            return $parent === null
                ? NotFoundController::response($request)
                : redirect()->to($request->getSchemeAndHttpHost().StorefrontUrl::catalogue(app()->getLocale(), 'category', $parent->slug), 301);
        }

        return null;
    }

    /**
     * P-345: the two closed categories are INACTIVE in the data (production closed them, `status = 0`),
     * so {@see self::visible()} never finds them and {@see self::intercept()} never sees them. Legacy
     * answers 301 to the parent on exactly these addresses (`shopProkatLegacyRedirect::$categorySlugs`,
     * reached from the plugin's `frontend_error` handler); without this they were a 404. The parent
     * must be active, as in legacy's `categoryUrl()`. No query string travels, as in legacy.
     */
    protected function retired(Request $request, string $slug): ?RedirectResponse
    {
        $closed = CatalogueCategory::query()->where('slug', $slug)->first();
        if ($closed === null || ! in_array($closed->slug, CategoryListing::closedSlugs(), true) || $closed->parent_id === null) {
            return null;
        }

        $parent = CatalogueCategory::query()->where('is_active', true)->find($closed->parent_id);

        return $parent === null
            ? null
            : redirect()->to($request->getSchemeAndHttpHost().StorefrontUrl::catalogue(app()->getLocale(), 'category', $parent->slug), 301);
    }

    protected function render(Request $request, Model $record, array $data): Response|RedirectResponse
    {
        $locale = app()->getLocale();
        $listing = new CategoryListing($record);

        $all = $listing->productIds();
        $filter = CategoryFilter::of($record, $all, $locale, $request->query->all());
        $ids = $filter->narrow($all);
        $narrowed = $filter->active();
        $perPage = max(1, (int) config('sites.prokat.per_page'));
        $pages = (int) ceil($ids->count() / $perPage);

        $asked = $request->query('page', 1);
        $page = max(1, is_scalar($asked) ? (int) $asked : 1);

        if ($page > 1 && $page > max(1, $pages)) {
            $query = $request->query->all();
            unset($query['page']);

            return redirect()->to(
                $request->getSchemeAndHttpHost().StorefrontUrl::catalogue($locale, 'category', $record->slug).($query !== [] ? '?'.http_build_query($query) : ''),
                301,
            );
        }

        $onPage = $ids->slice(($page - 1) * $perPage, $perPage)->values();
        $loaded = ProductCards::load($onPage);
        $products = ProductCards::of($onPage, $locale, $loaded);

        $subcategories = $listing->subcategories()->map(fn (CatalogueCategory $sub) => [
            'id' => $sub->id,
            'legacy_id' => $sub->legacy_id === null ? null : (int) $sub->legacy_id,
            'name' => $this->translated($sub->translations, 'name') ?? $sub->slug,
            'url' => StorefrontUrl::catalogue($locale, 'category', $sub->slug),
            'image' => $sub->image,
        ])->all();

        // No fallback to another language: a description in the wrong language is worse than none.
        $description = trim((string) $record->translations->firstWhere('locale', $locale)?->description);
        $description = $description === ''
            ? null
            : preg_replace(['~<h1([^>]*)>~i', '~</h1>~i'], ['<h2$1>', '</h2>'], $description);

        $rawQuery = (string) $request->server->get('QUERY_STRING', '');
        $name = $this->translated($record->translations, 'name') ?? $record->slug;
        $own = $record->translations->firstWhere('locale', $locale);
        $meta = PageMeta::category($locale, $name, $own?->seo_title, $own?->seo_description, $page);

        $root = $request->getSchemeAndHttpHost();
        $jsonLd = (new CatalogueJsonLd($root, $locale))->category(
            $root.StorefrontUrl::catalogue($locale, 'category', $record->slug).($page > 1 && ! $narrowed ? '?page='.$page : ''),
            $name,
            $meta['description'],
            CategoryTrail::of($record, $locale, false),
            $onPage->take(CatalogueJsonLd::LIST_LIMIT)->map(fn (int $id) => [
                'product' => $loaded[$id],
                'name' => $this->translated($loaded[$id]->translations, 'name') ?? $loaded[$id]->slug,
                'url' => StorefrontUrl::catalogue($locale, 'product', $loaded[$id]->slug),
                'image' => $loaded[$id]->images->first(),
            ])->all(),
            __('sites.menu.home'),
            StorefrontUrl::path($locale),
        );

        // P-620: the category page wears the owner's SOLAR theme, which names its own routes and shows the
        // shop's FAQ. The FAQ is the one we have - it is about the rental and not about a category, and it
        // is the same source the home page and the structured data read (a FAQ per category is its own card).
        $faq = Lang::has('home.faq.items', $locale, false) ? (array) __('home.faq.items', [], $locale) : [];

        return $this->page($request, 'sites.prokat.category', 'category/'.$record->slug, [
            'solarLinks' => SolarLinks::of($locale),
            'faq' => $faq === [] ? null : [
                'title' => (string) __('home.faq.title', [], $locale),
                'items' => $faq,
                'link' => StorefrontUrl::path($locale, (string) config("sites.landings.links.{$locale}.faq")),
            ],
            'jsonLd' => $jsonLd,
            'crumbs' => CatalogueJsonLd::crumbs(CategoryTrail::of($record, $locale, false), $name, __('sites.menu.home'), StorefrontUrl::path($locale)),
            'name' => $name,
            'socialKind' => 'category',
            'socialPicture' => $record->image,
            'metaTitle' => $meta['title'],
            'metaDescription' => $meta['description'],
            'products' => $products,
            'subcategories' => $subcategories,
            // Legacy prints the description above or below the list on page one only, and
            // always when the list is empty.
            'description' => $narrowed ? null : ($products === [] || $page === 1 ? $description : null),
            // Legacy: `$seo_is_first_category_page` - no `page` or page 1, not on `?page=2`.
            'priceTable' => $page === 1 && ! $narrowed ? (new RentalPriceTable($record, $locale))->build() : null,
            // P-335: the theme's text blocks of nine categories, bound by legacy_id (see CategorySeo).
            'seo' => CategorySeo::for($record->legacy_id === null || $narrowed ? null : (int) $record->legacy_id, $locale, $page, $products, $subcategories),
            // P-460: the form, and what a visitor sees when the picked values leave nothing.
            'filter' => $filter->exists() ? [
                'facets' => $filter->facets(),
                'active' => $narrowed,
                'count' => $filter->pickedCount(),
                'action' => StorefrontUrl::catalogue($locale, 'category', $record->slug),
            ] : null,
            'narrowedToNothing' => $narrowed && $products === [],
            'pageLinks' => PageLinks::for($pages, $page, StorefrontUrl::catalogue($locale, 'category', $record->slug), $request->query->all()),
            'noindex' => $rawQuery !== '' && preg_match('/^page=[2-9][0-9]*$/', $rawQuery) !== 1 ? 'noindex,follow' : false,
        ], $page > 1 && ! $narrowed ? '?page='.$page : '', ContentLocale::advertisedIn($record->translations));
    }
}
