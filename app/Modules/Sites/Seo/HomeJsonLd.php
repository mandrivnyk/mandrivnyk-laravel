<?php

namespace App\Modules\Sites\Seo;

/**
 * P-326: the structured data of the home page, as arrays ready for {@see JsonLd::encode()}.
 *
 * The organisation block ({@see OrganizationJsonLd}) is on every page of production. Two more are the
 * home page's alone, and the snapshot (`json_ld_types`, 2026-09-22) says which language gets which:
 *
 * - `WebSite` - legacy's `head.html` prints it when the address is exactly `/`, so on the Ukrainian home
 *   page only; it is on one page of 454 and nowhere else. Its values are legacy's.
 * - `FAQPage` with a `Question` and an `Answer` each - the FAQ of `home.faq-ua.html`, which legacy prints
 *   in Ukrainian only. The questions come from `lang/uk/home.php` (the theme's own text), none is made up,
 *   and a language without that key gets no block rather than an empty one.
 *
 * The result is 12 types on the Ukrainian page and 8 on the Russian one, as in the snapshot - not a gap to
 * level out. Nothing about the park's stock or bookings is in any of it (ADR 0010).
 */
final class HomeJsonLd
{
    /**
     * @param  list<array{0: string, 1: string, 2: string}>  $faq  question, visible answer, answer as the block prints it; empty: no FAQ in this language
     * @return list<array<string, mixed>>
     */
    public static function blocks(string $root, string $locale, array $faq): array
    {
        $root = rtrim($root, '/');
        $blocks = [OrganizationJsonLd::data($root)];

        if ($locale === 'uk') {
            $blocks[] = [
                '@context' => 'https://schema.org',
                '@type' => 'WebSite',
                '@id' => $root.'/#website',
                'url' => $root.'/',
                'name' => 'Mandrivnyk',
                'alternateName' => 'Мандрівник',
                'inLanguage' => ['uk-UA', 'ru-RU'],
                'publisher' => ['@id' => $root.'/#organization'],
            ];
        }

        if ($faq !== []) {
            $blocks[] = [
                '@context' => 'https://schema.org',
                '@type' => 'FAQPage',
                'mainEntity' => array_map(static fn (array $item) => [
                    '@type' => 'Question',
                    'name' => $item[0],
                    'acceptedAnswer' => ['@type' => 'Answer', 'text' => $item[2]],
                ], $faq),
            ];
        }

        return $blocks;
    }
}
