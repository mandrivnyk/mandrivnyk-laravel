<?php

namespace App\Modules\Sites\Seo;

/**
 * P-360: the structured data of a static page, as arrays ready for {@see JsonLd::encode()}.
 *
 * The snapshot (`json_ld_types`, 2026-09-22) gives every static page the eight types of the organisation
 * block of legacy's `head.html` - the block the category and the product print ({@see OrganizationJsonLd},
 * the same code) - and the two FAQ pages three more: `FAQPage`, `Question`, `Answer` ({@see FaqJsonLd}).
 * Nothing else: no `WebPage`, no `BreadcrumbList`. Nothing about the park's stock or bookings is in it (ADR 0010).
 */
final class StaticPageJsonLd
{
    /** @return list<array<string, mixed>> */
    public static function blocks(string $root, string $content): array
    {
        $blocks = [OrganizationJsonLd::data($root)];

        $faq = FaqJsonLd::block($content);
        if ($faq !== null) {
            $blocks[] = $faq;
        }

        return $blocks;
    }
}
