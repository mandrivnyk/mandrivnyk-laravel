<?php

namespace App\Modules\Sites\Seo;

use Carbon\CarbonImmutable;

/**
 * P-360: the structured data of a blog post - the one `BlogPosting` block of legacy's blog app
 * (`blogFrontendPostAction`, lines 152-174, printed by the blog theme's `head.html`).
 *
 * The snapshot gives a post four types and no more: `BlogPosting`, `WebPage` (its `mainEntityOfPage`),
 * `Person` (its `author`) and `Organization` (its `publisher`). The post does NOT carry the eight types
 * of the shop's organisation block, so that block is not printed here.
 *
 * Every value is the post's own: the address is the one the page is served on, the headline its title,
 * the description the one the page prints in its meta ({@see BlogPostMeta}), the language the blog's, the
 * dates its `published_at` (legacy prints the same one for both, as there is no later date in the data).
 * The dates carry no zone: the stored value has none, and a zone made up would shift the moment.
 *
 * **The author is the post's `author_name` or nothing.** Legacy takes the name from the contact the post
 * belongs to; our table holds `author_name` empty for all 14 posts (the import carried legacy's empty
 * `contact_name`, not the contact's name), so today no post prints a `Person`. Where the name is empty the
 * `author` key is left out - no name is made up and no anonymous `Person` is printed in its place.
 *
 * Nothing about the park's stock or bookings is in it (ADR 0010).
 */
final class BlogPostJsonLd
{
    /**
     * @param  string  $root  scheme and host the page is served on, without a trailing slash
     * @param  string  $path  the address of the post, with the trailing slash
     * @return array<string, mixed>
     */
    public static function block(string $root, string $locale, string $path, string $title, string $description, ?string $publishedAt, ?string $author): array
    {
        $root = rtrim($root, '/');
        $url = $root.$path;
        $published = $publishedAt === null ? null : CarbonImmutable::parse($publishedAt)->format('Y-m-d\TH:i:s');
        $author = trim((string) $author);

        return array_filter([
            '@context' => 'https://schema.org',
            '@type' => 'BlogPosting',
            '@id' => $url.'#blogposting',
            'url' => $url,
            'mainEntityOfPage' => ['@type' => 'WebPage', '@id' => $url],
            'headline' => $title,
            'description' => $description,
            'inLanguage' => $locale,
            'datePublished' => $published,
            'dateModified' => $published,
            'author' => $author === '' ? null : ['@type' => 'Person', 'name' => $author],
            'publisher' => ['@type' => 'Organization', 'name' => 'Mandrivnyk', 'url' => $root.'/'],
        ], static fn (mixed $value) => $value !== null);
    }
}
