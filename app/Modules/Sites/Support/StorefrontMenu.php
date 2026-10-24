<?php

namespace App\Modules\Sites\Support;

use App\Modules\Content\Models\Blog;
use App\Modules\Content\Models\BlogPost;
use App\Modules\Rental\Models\CatalogueCategory;

/**
 * P-451: what the frame of every storefront page shows to get somewhere - the horizontal bar, the
 * "Catalogue" tree beside the content and the "Blog" block with the freshest posts.
 *
 * Read from the tables as they are: a category is shown when it is active and so is every ancestor (the rule the
 * category page and the home page apply), in the order of the home page's cards. Nothing here is invented or renamed,
 * and nothing touches the park's stock or bookings (ADR 0010). One query for the tree, one for the posts, per page.
 *
 * - `bar`: the first {@see BAR_SIZE} roots, then `more` - the rest of the roots, behind "...";
 * - `tree`: all roots with their sub-sections; the roots named in `sites.prokat.menu.apart` go last, apart.
 */
final class StorefrontMenu
{
    public const BAR_SIZE = 4;

    public const POSTS = 3;

    /**
     * @return array{bar: list<array<string, mixed>>, more: list<array<string, mixed>>, tree: list<array<string, mixed>>, apart: list<array<string, mixed>>, posts: list<array<string, mixed>>, blog: ?string}
     */
    public static function for(string $locale): array
    {
        $roots = self::roots($locale);
        $apartSlugs = (array) config('sites.prokat.menu.apart', []);
        $apart = array_values(array_filter($roots, fn (array $root) => in_array($root['slug'], $apartSlugs, true)));
        $main = array_values(array_filter($roots, fn (array $root) => ! in_array($root['slug'], $apartSlugs, true)));

        return [
            'bar' => array_slice($main, 0, self::BAR_SIZE),
            'more' => [...array_slice($main, self::BAR_SIZE), ...$apart],
            'tree' => $main,
            'apart' => $apart,
            'posts' => self::posts($locale),
            'blog' => config("sites.blogs.{$locale}.path") !== null ? StorefrontUrl::blog($locale) : null,
        ];
    }

    /** @return list<array<string, mixed>> */
    private static function roots(string $locale): array
    {
        $active = CatalogueCategory::query()->with('translations')->where('is_active', true)
            ->orderByRaw('tree_order is null')->orderBy('tree_order')->orderBy('sort')->orderBy('id')->get();
        $byParent = $active->groupBy(fn (CatalogueCategory $category) => $category->parent_id ?? 0);

        $node = function (CatalogueCategory $category) use (&$node, $byParent, $locale): array {
            $translation = $category->translations->firstWhere('locale', $locale) ?? $category->translations->first();

            return [
                'slug' => $category->slug,
                'name' => $translation?->name ?? $category->slug,
                'url' => StorefrontUrl::catalogue($locale, 'category', $category->slug),
                'children' => ($byParent->get($category->id) ?? collect())->map($node)->values()->all(),
            ];
        };

        // Only what hangs from an active root is reachable; a child of an inactive parent never gets here.
        return ($byParent->get(0) ?? collect())->map($node)->values()->all();
    }

    /** @return list<array{title: string, href: string, date: ?string, datetime: ?string}> */
    private static function posts(string $locale): array
    {
        $config = config("sites.blogs.{$locale}");
        $blog = $config === null ? null : Blog::query()->where('slug', $config['blog'])->where('locale', $locale)->where('status', 'public')->first();
        if ($blog === null) {
            return [];
        }

        return $blog->posts()->where('status', 'published')->orderByDesc('published_at')->orderByDesc('id')->limit(self::POSTS)->get()
            ->map(fn (BlogPost $post) => [
                'title' => $post->title,
                'href' => StorefrontUrl::blog($locale, $post->slug),
                'date' => $post->published_at === null ? null : \Illuminate\Support\Carbon::parse($post->published_at)->locale($locale)->translatedFormat('j F Y'),
                'datetime' => $post->published_at === null ? null : \Illuminate\Support\Carbon::parse($post->published_at)->format('Y-m-d'),
            ])->all();
    }
}
