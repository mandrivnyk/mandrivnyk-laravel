<?php

namespace App\Modules\Sites\Seo;

use App\Modules\Content\Models\Blog;
use App\Modules\Content\Models\BlogPost;
use App\Modules\Content\Models\BlogPostParam;
use App\Modules\Sites\Support\StorefrontUrl;

/**
 * P-328: the address of a blog post in the other language - read from the data, never made from a slug.
 *
 * Legacy keeps the pair in the post's own params (`seo_hreflang_uk`, `seo_hreflang_ru`) and its theme
 * prints `hreflang` only when BOTH are there (`head.html`). The slugs of the two blogs are not derived
 * from one another (P-310 showed how derived correspondences end), so there is no other source.
 *
 * A pair is used only when it holds together: the address it gives for the post's own language is the
 * post's own, and the address it gives for the other language is a published post of the other
 * language's public blog. Anything less is no pair, and a post with no pair prints none: nothing is put in
 * its place, not even the index of the other blog. `content:blog:verify` names a pair that does not hold.
 *
 * Nothing here may touch the park's stock or bookings (ADR 0010): the inputs are the post's own params.
 */
final class BlogPostPair
{
    /**
     * @return array<string, string>|null language => path of this same post, in the order of `config('sites.blogs')`; null - no pair
     */
    public static function for(BlogPost $post, string $locale): ?array
    {
        $named = $post->params()->whereIn('name', [BlogPostParam::HREFLANG_UK, BlogPostParam::HREFLANG_RU])->pluck('value', 'name');
        $uk = (string) ($named[BlogPostParam::HREFLANG_UK] ?? '');
        $ru = (string) ($named[BlogPostParam::HREFLANG_RU] ?? '');
        if ($uk === '' || $ru === '') {
            return null;
        }

        $pair = ['uk' => $uk, 'ru' => $ru];
        $other = $locale === 'uk' ? 'ru' : 'uk';
        if ($pair[$locale] !== StorefrontUrl::blog($locale, $post->slug) || ! self::exists($other, $pair[$other])) {
            return null;
        }

        $ordered = [];
        foreach (array_keys((array) config('sites.blogs')) as $language) {
            $ordered[$language] = $pair[$language];
        }

        return $ordered;
    }

    private static function exists(string $locale, string $path): bool
    {
        $prefix = '/'.config("sites.blogs.{$locale}.path").'/';
        if (! str_starts_with($path, $prefix) || ! str_ends_with($path, '/')) {
            return false;
        }
        $slug = substr($path, strlen($prefix), -1);
        if ($slug === '' || str_contains($slug, '/')) {
            return false;
        }

        $blog = Blog::query()
            ->where('slug', (string) config("sites.blogs.{$locale}.blog"))
            ->where('locale', $locale)
            ->where('status', 'public')
            ->first();
        $found = $blog?->posts()->where('status', 'published')->where('slug', $slug)->first();

        return $found !== null && $found->slug === $slug;
    }
}
