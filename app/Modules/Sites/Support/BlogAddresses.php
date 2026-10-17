<?php

namespace App\Modules\Sites\Support;

use App\Modules\Content\Models\Blog;

/**
 * P-320: every blog address the storefront serves - the index of each blog and each published
 * post - read from the database the application is configured with. The parity check holds this
 * list against the snapshot to name what is served and not in it.
 */
final class BlogAddresses
{
    /**
     * @return list<string> paths with the trailing slash, in storage form (a slug percent-encoded)
     */
    public static function served(): array
    {
        $paths = [];
        foreach ((array) config('sites.blogs') as $locale => $config) {
            $blog = Blog::query()->where('slug', $config['blog'])->where('locale', $locale)->where('status', 'public')->first();
            if ($blog === null) {
                continue;
            }
            $paths[] = StorefrontUrl::blog($locale);
            foreach ($blog->posts()->where('status', 'published')->orderBy('id')->pluck('slug') as $slug) {
                $paths[] = StorefrontUrl::blog($locale, $slug);
            }
        }

        return $paths;
    }
}
