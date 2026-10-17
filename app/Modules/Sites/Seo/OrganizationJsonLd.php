<?php

namespace App\Modules\Sites\Seo;

/**
 * P-321: the one structured-data block the intent landings carry - the organisation. It is the block
 * of legacy's `head.html` (theme `supreme`, lines 10-55), which prints it on every page; the snapshot
 * says the same of the landings: exactly eight types, `Organization`, `LocalBusiness`, `Store`,
 * `OfferCatalog`, `City`, `Country`, `PostalAddress`, `ContactPoint`, and no `WebPage`,
 * `BreadcrumbList`, `Product` or `ItemList`.
 *
 * The values are legacy's, word for word (the owner keeps the street off the site, so the address
 * has a town and a region only). Two things are NOT carried: `logo` and `image`, which point at a
 * file of the legacy theme that this storefront does not have; adding an address that answers 404 is
 * worse than leaving the field out.
 *
 * This is NOT the JSON-LD of the storefront (P-315): the other pages, and the types they add, belong
 * to that card, which will move this block into the frame and print it everywhere. Until then the
 * landings are the only pages with it. Nothing about the park's stock or bookings is in it (ADR 0010).
 */
final class OrganizationJsonLd
{
    /** @return array<string, mixed> */
    public static function data(string $root): array
    {
        $root = rtrim($root, '/');

        return [
            '@context' => 'https://schema.org',
            '@type' => ['Organization', 'LocalBusiness', 'Store'],
            '@id' => $root.'/#organization',
            'name' => 'Mandrivnyk',
            'alternateName' => ['Mandrivnyk ПРОКАТ', 'Мандрівник'],
            'url' => $root.'/',
            'telephone' => '+380936624936',
            'email' => 'shop@mandrivnyk.kiev.ua',
            'address' => [
                '@type' => 'PostalAddress',
                'addressLocality' => 'Буча',
                'addressRegion' => 'Київська область',
                'addressCountry' => 'UA',
            ],
            'hasMap' => 'https://maps.google.com/?cid=10385598911716003171',
            'sameAs' => ['https://maps.google.com/?cid=10385598911716003171'],
            'description' => 'Прокат туристичного спорядження з доставкою по Україні (Нова Пошта) і самовивозом у Бучі. Туристичний, похідний та кемпінговий інвентар.',
            'areaServed' => [
                ['@type' => 'City', 'name' => 'Київ'],
                ['@type' => 'City', 'name' => 'Буча'],
                ['@type' => 'Country', 'name' => 'Україна'],
            ],
            'contactPoint' => [[
                '@type' => 'ContactPoint',
                'contactType' => 'customer support',
                'telephone' => '+380936624936',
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
        return (string) json_encode(self::data($root), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_PRETTY_PRINT);
    }
}
