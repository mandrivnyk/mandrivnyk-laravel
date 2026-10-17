<?php

namespace App\Modules\Sites\Support;

/**
 * P-329: the blog post slugs that were renamed after the production sitemap of 2026-09-22 named them.
 *
 * Legacy post 7 of the Ukrainian blog changed its slug (and its text) in the fresh dump. The old address is
 * in production's `sitemap.xml` of 22.09, so it was published to the search engines; it answers 404 here
 * unless it leads to the post. This is the owner's decision of 2026-10-17 from those facts, NOT a copy of
 * production's behaviour today (nobody has looked at the live site).
 *
 * The list is named, never computed: slugs of languages and generations are not derivable from each other
 * (P-310), and nothing is normalised. One entry per locale and old slug; the target is looked up by the
 * controller and answered only while it is a published post of that blog. A slug is compared byte for byte.
 */
final class RenamedBlogPosts
{
    /**
     * locale => [retired slug => current slug].
     *
     * @var array<string, array<string, string>>
     */
    public const RENAMES = [
        'uk' => [
            'pdgotovka-do-zimovogo-pokhodu-v-karpati-dealniy-gd-dlya-amatorv' => 'shcho-vzyati-v-zimoviy-pokhid-u-karpati-spisok-sporyadzhennya',
        ],
    ];

    /** The current slug for a retired one in this language, or `null` when the slug was never retired. */
    public static function movedTo(string $locale, string $slug): ?string
    {
        return self::RENAMES[$locale][$slug] ?? null;
    }
}
