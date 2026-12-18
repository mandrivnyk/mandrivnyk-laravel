<?php

namespace App\Modules\Sites\Http\Controllers\Prokat;

use App\Modules\Rental\Etl\RenamedProductSlugs;
use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\RentalShopSetting;
use App\Modules\Sites\Catalogue\CardPrices;
use App\Modules\Sites\Catalogue\CategoryTrail;
use App\Modules\Sites\Catalogue\DepositLine;
use App\Modules\Sites\Catalogue\ProductGuide;
use App\Modules\Sites\Catalogue\ProductPage;
use App\Modules\Sites\Catalogue\RentalCalculation;
use App\Modules\Sites\Catalogue\RentalVariants;
use App\Modules\Sites\Catalogue\SaleOffers;
use App\Modules\Sites\Seo\CatalogueJsonLd;
use App\Modules\Sites\Seo\PageMeta;
use App\Modules\Sites\Support\ContentLocale;
use App\Modules\Sites\Support\GuestLists;
use App\Modules\Sites\Support\RetiredHiddenProductAddresses;
use App\Modules\Sites\Support\SocialCard;
use App\Modules\Sites\Support\SolarLinks;
use App\Modules\Sites\Support\StorefrontUrl;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Validator;

/**
 * `/product/<slug>/` (P-306): gallery, variants, type and characteristics, tags, price and the
 * tariff table - see {@see ProductPage}. Deliberately reads nothing about the fleet, stock or
 * bookings - ADR 0010; `AvailabilityStaysBehindTheBackendTest` keeps it that way.
 */
class ProductController extends CatalogueRecordController
{
    protected const KIND = 'product';

    protected function visible(): Builder
    {
        return CatalogueProduct::query()->with(ProductPage::relations())->where('is_published', true);
    }

    /** P-310: the two spellings production retired on 2026-09-22 answer 301 to the current ones. */
    protected function movedTo(string $slug): ?string
    {
        // P-357: byte for byte first, then by legacy's key of the map (`+`, `%20`, a line break, a Latin "x" for "х").
        $to = RenamedProductSlugs::movedTo($slug) ?? RenamedProductSlugs::movedToByKey($slug);

        return $to !== null && $this->visible()->where('slug', $to)->exists() ? $to : null;
    }

    /**
     * A hidden product (`is_published = false`, legacy `status = 0`) is not a page, but its address
     * is not a 404 either. The rule is production's `redirectHiddenProduct()`
     * (`legacy/prokat/wa-apps/shop/plugins/prokat/lib/shopProkat.plugin.php`, lines 881-893): 301 to
     * the product's own category when that is active (`categoryUrl()`, lines 898-908), else to the
     * catalogue root. One hop, no query string, in the language asked.
     *
     * Two sources, one rule (P-345, P-357): the products WE HAVE (39 on 2026-10-18), read from our
     * rows; and the 294 hidden legacy products that P-46 left out of the import and that have no
     * row here - their addresses are the frozen list {@see RetiredHiddenProductAddresses}.
     *
     * NOT carried over, on purpose: legacy's exception for XHR and for a signed-in user with the
     * `backend` right (line 883), who keeps the product page. Our admin has no "view on the site"
     * link (measured 2026-10-18), so nobody arrives here from the panel.
     */
    protected function retired(Request $request, string $slug): ?RedirectResponse
    {
        $hidden = CatalogueProduct::query()->where('slug', $slug)->where('is_published', false)->first();
        if ($hidden !== null) {
            $target = $hidden->canonicalCategory()->where('is_active', true)->value('slug');
        } else {
            $target = RetiredHiddenProductAddresses::targetFor($slug);
            if ($target === null) {
                return null;
            }
            // The list holds a category of our catalogue; one that is not active here gives no address, as in legacy.
            $target = CatalogueCategory::query()->where('is_active', true)->where('slug', $target)->value('slug');
        }
        $target ??= CatalogueCategory::query()->where('is_active', true)->where('slug', (string) config('sites.prokat.retired_categories_target'))->value('slug');

        return $target === null
            ? null
            : redirect()->to($request->getSchemeAndHttpHost().StorefrontUrl::catalogue(app()->getLocale(), 'category', $target), 301);
    }

    protected function render(Request $request, Model $record, array $data): Response
    {
        $locale = app()->getLocale();
        $page = new ProductPage($record, $locale);
        $own = $record->translations->firstWhere('locale', $locale);
        $meta = PageMeta::product($locale, $page->name(), $page->weekendPrice(), $own?->seo_title, $own?->seo_description);

        $category = $record->canonicalCategory()->with('translations')->first();
        $rows = $page->attributes()['rows'];
        $jsonLd = (new CatalogueJsonLd($request->getSchemeAndHttpHost(), $locale))->product(
            $record,
            $request->getSchemeAndHttpHost().StorefrontUrl::catalogue($locale, 'product', $record->slug),
            $page->name(),
            $meta['description'],
            $category === null ? [] : CategoryTrail::of($category, $locale, true),
            $page->images(),
            array_map(fn (array $row) => ['name' => $row['name'], 'value' => implode(', ', array_values(array_unique(array_column($row['entries'], 'text'))))], $rows),
            $page->tags(),
            $page->categoryNames(),
            $page->brand(),
            __('sites.menu.home'),
            StorefrontUrl::path($locale),
        );

        return $this->page($request, 'sites.prokat.product', 'product/'.$record->slug, [
            'jsonLd' => $jsonLd,
            // P-623: what the SOLAR frame needs - the theme's named routes, and the slug of the category the
            // product stands in, so the column beside the page opens that branch (P-451) as it does on a category.
            'solarLinks' => SolarLinks::of($locale),
            'categorySlug' => $category?->slug,
            'crumbs' => CatalogueJsonLd::crumbs($category === null ? [] : CategoryTrail::of($category, $locale, true), $page->name(), __('sites.menu.home'), StorefrontUrl::path($locale)),
            'name' => $page->name(),
            'socialKind' => 'product',
            // P-448: what the product card prints that the page's own title does not carry.
            'socialProduct' => [
                'title' => $record->shareTitle($locale) ?? $page->name(),
                'price' => SocialCard::amount($record->price),
                'video' => filled($record->video_url) ? trim($record->video_url) : null,
            ],
            'socialPicture' => $page->images()->first(),
            'metaTitle' => $meta['title'],
            'metaDescription' => $meta['description'],
            'images' => $page->images(),
            'prices' => CardPrices::of($record),
            'depositLine' => DepositLine::of(CardPrices::of($record)['deposit'], RentalShopSetting::current()->depositRule()),
            'attributes' => $page->attributes(),
            'tags' => $page->tagLinks(),
            'tariff' => $page->tariff(),
            'calculatorUrl' => StorefrontUrl::catalogue($locale, 'product', $record->slug).'calculate/',
            // P-624: where the calculator's form goes when there is no script - this page itself.
            'productUrl' => StorefrontUrl::catalogue($locale, 'product', $record->slug),
            'cartAddUrl' => StorefrontUrl::path($locale, 'cart').'add/',
            'cartProduct' => $record->slug,
            // P-590: the id the guest lists name this product by (legacy's `data-product`), printed on the heading.
            'productId' => (int) $record->id,
            // P-591: whether it is on the visitor's list of favourites already - read from the same cookie the
            // script writes, so the button is drawn in the right state by the SERVER and does not flicker.
            'inFavourites' => GuestLists::has(GuestLists::FAVOURITES, (int) $record->id, $request),
            'inComparison' => GuestLists::has(GuestLists::COMPARE, (int) $record->id, $request),
            // P-494: what this product's renter chooses between, or an empty list when there is nothing to choose.
            'variantChoices' => RentalVariants::choices($record, $locale),
            // P-507: ONE list of what can be bought - used pieces and new variants together, each with whether it can be
            // bought right now; the rules stay in UsedForSale and NewForSale, and SaleOffers only asks them.
            'offers' => $offers = SaleOffers::of($record, $locale),
            'firstOffer' => SaleOffers::firstAvailable($offers),
            'buyUrl' => StorefrontUrl::path($locale, 'cart').'buy/',
            'closedDates' => $page->closedDates(),
            // P-624: the calculator without JavaScript. Its form is a plain GET to this very page, so a
            // visitor whose script did not load presses «Порахувати» and the SERVER answers - the same
            // numbers, from the same one place (ADR 0033: the page works, the script makes it quicker).
            // Nothing is judged here that the fetch road does not judge; a query that is not three good
            // values is simply not an answer, and the panel stays as it is on a first visit.
            'calculated' => $this->calculated($request, $record),
            'summary' => $page->summary(),
            'description' => $page->description(),
            // P-655: null for most products - the view then prints no «Комплектація» tab.
            'kit' => $page->kit(),
            'guide' => ProductGuide::for($category?->slug, $locale),
            'related' => $page->related(),
        ], '', ContentLocale::advertisedIn($record->translations));
    }

    /**
     * P-624: the numbers for `?from=&to=&quantity=` - the calculator's road without a script.
     *
     * @return array<string, mixed>|null
     */
    private function calculated(Request $request, CatalogueProduct $product): ?array
    {
        $from = (string) $request->query('from', '');
        $to = (string) $request->query('to', '');
        $quantity = $request->query('quantity', '');

        if ($from === '' || $to === '' || ! ctype_digit((string) $quantity) || (int) $quantity < 1) {
            return null;
        }

        $validator = Validator::make(['from' => $from, 'to' => $to], [
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        if ($validator->fails()) {
            return ['refused' => 'invalid'];
        }

        return RentalCalculation::of($product, $from, $to, (int) $quantity);
    }
}
