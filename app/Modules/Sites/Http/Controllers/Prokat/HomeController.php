<?php

namespace App\Modules\Sites\Http\Controllers\Prokat;

use App\Modules\Sites\Catalogue\HomePage;
use App\Modules\Sites\Catalogue\RentalPriceTable;
use App\Modules\Sites\Seo\HomeJsonLd;
use App\Modules\Sites\Support\StorefrontUrl;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Lang;

/**
 * `/` and `/ru/` (P-326): the three scenario cards, the root and the popular categories, the product
 * sets, the FAQ (Ukrainian only, as on production) and the structured data ({@see HomeJsonLd}).
 *
 * The price table of all models (P-456) is {@see RentalPriceTable} with no category, as legacy's `home.html`.
 *
 * Not on this page yet, and said so: the icons of the service blocks, the brand text. Reads nothing
 * about the park's stock or bookings - ADR 0010; `AvailabilityStaysBehindTheBackendTest` keeps it so.
 */
class HomeController extends StorefrontController
{
    public function __invoke(Request $request): Response
    {
        $locale = app()->getLocale();
        $page = new HomePage($locale);

        $faq = Lang::has('home.faq.items', $locale, false) ? (array) __('home.faq.items', [], $locale) : [];
        $faqLink = StorefrontUrl::path($locale, (string) config("sites.landings.links.{$locale}.faq"));

        return $this->page($request, 'sites.prokat.home', '', [
            'socialKind' => 'home',
            'jsonLd' => HomeJsonLd::blocks($request->getSchemeAndHttpHost(), $locale, $faq),
            'services' => $page->services(),
            'intents' => $page->intents(),
            'rootCategories' => $page->rootCategories(),
            'popularCategories' => $page->popularCategories(),
            'priceTable' => (new RentalPriceTable(null, $locale))->build(),
            'collections' => $page->collections(),
            'faq' => $faq === [] ? null : ['title' => (string) __('home.faq.title', [], $locale), 'items' => $faq, 'link' => $faqLink],
        ]);
    }
}
