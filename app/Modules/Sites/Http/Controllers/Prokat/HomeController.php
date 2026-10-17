<?php

namespace App\Modules\Sites\Http\Controllers\Prokat;

use App\Modules\Sites\Catalogue\HomePage;
use App\Modules\Sites\Seo\HomeJsonLd;
use App\Modules\Sites\Support\StorefrontUrl;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Lang;

/**
 * `/` and `/ru/` (P-326): the three scenario cards, the root and the popular categories, the product
 * sets, the FAQ (Ukrainian only, as on production) and the structured data ({@see HomeJsonLd}).
 *
 * Not on this page yet, and said so: the service blocks (legacy's `home_services`: their texts live in the
 * theme's settings, not in the database), the price table of all models, the brand text. Reads nothing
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
            'jsonLd' => HomeJsonLd::blocks($request->getSchemeAndHttpHost(), $locale, $faq),
            'intents' => $page->intents(),
            'rootCategories' => $page->rootCategories(),
            'popularCategories' => $page->popularCategories(),
            'collections' => $page->collections(),
            'faq' => $faq === [] ? null : ['title' => (string) __('home.faq.title', [], $locale), 'items' => $faq, 'link' => $faqLink],
        ]);
    }
}
