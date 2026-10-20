<?php

namespace App\Modules\Sites\Seo;

use App\Modules\Rental\Settings\PickupPlace;
use App\Modules\Rental\Settings\ShopPhone;

/**
 * P-321: the one structured-data block the intent landings carry - the organisation. It is the block
 * of legacy's `head.html` (theme `supreme`, lines 10-55), which prints it on every page; the snapshot
 * says the same of the landings: exactly eight types, `Organization`, `LocalBusiness`, `Store`,
 * `OfferCatalog`, `City`, `Country`, `PostalAddress`, `ContactPoint`, and no `WebPage`,
 * `BreadcrumbList`, `Product` or `ItemList`.
 *
 * The values are legacy's, word for word, with ONE exception, named in ADR 0014 as the eighth port
 * deviation: the description names the town in the nominative after a preceding noun, where legacy has it
 * in the locative, because the town is read from the shop location (P-390) and a name read from data
 * cannot be declined. The town itself is never written here -- a test forbids the literal, and it caught
 * this very docblock when the exception was first explained by quoting it.
 * The owner keeps the street off the site, so the address has a town and a region only. Two things are NOT carried: `logo` and `image`, which point at a
 * file of the legacy theme that this storefront does not have; adding an address that answers 404 is
 * worse than leaving the field out.
 *
 * P-315: the category and the product pages print this same block, and add the types of their own
 * ({@see CatalogueJsonLd}); production prints it on every page, but the home page (P-326), the static pages (P-360)
 * and the blog belong to other cards, so it is pushed by the pages that have been done, not by the
 * frame. Nothing about the park's stock or bookings is in it (ADR 0010).
 */
final class OrganizationJsonLd
{
    /** @return array<string, mixed> */
    public static function data(string $root): array
    {
        $root = rtrim($root, '/');
        $phone = ShopPhone::current()->e164;
        $town = PickupPlace::town();

        return [
            '@context' => 'https://schema.org',
            '@type' => ['Organization', 'LocalBusiness', 'Store'],
            '@id' => $root.'/#organization',
            'name' => 'Mandrivnyk',
            'alternateName' => ['Mandrivnyk ПРОКАТ', 'Мандрівник'],
            'url' => $root.'/',
            'telephone' => $phone,
            'email' => 'shop@mandrivnyk.kiev.ua',
            'address' => ['@type' => 'PostalAddress']
                + ($town === null ? [] : ['addressLocality' => $town])
                + ['addressRegion' => 'Київська область', 'addressCountry' => 'UA'],
            'hasMap' => 'https://maps.google.com/?cid=10385598911716003171',
            'sameAs' => ['https://maps.google.com/?cid=10385598911716003171'],
            'description' => 'Прокат туристичного спорядження з доставкою по Україні (Нова Пошта) і самовивозом'.($town === null ? '' : ' у місті '.$town).'. Туристичний, похідний та кемпінговий інвентар.',
            'areaServed' => [
                ['@type' => 'City', 'name' => 'Київ'],
                ...($town === null ? [] : [['@type' => 'City', 'name' => $town]]),
                ['@type' => 'Country', 'name' => 'Україна'],
            ],
            'contactPoint' => [[
                '@type' => 'ContactPoint',
                'contactType' => 'customer support',
                'telephone' => $phone,
                'email' => 'shop@mandrivnyk.kiev.ua',
                'availableLanguage' => ['uk', 'ru'],
                'areaServed' => 'UA',
            ]],
            'hasOfferCatalog' => [
                '@type' => 'OfferCatalog',
                'name' => 'Прокат туристичного спорядження',
                'url' => $root.'/',
            ],
        ];
    }

    public static function json(string $root): string
    {
        return JsonLd::encode(self::data($root));
    }
}
