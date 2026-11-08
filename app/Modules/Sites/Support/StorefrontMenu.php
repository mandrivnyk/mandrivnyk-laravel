<?php

namespace App\Modules\Sites\Support;

use App\Modules\Content\Models\Blog;
use App\Modules\Content\Models\BlogPost;
use App\Modules\Rental\Models\CatalogueCategory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

/**
 * P-451: what the frame of every storefront page shows to get somewhere - the horizontal bar, the
 * "Catalogue" tree beside the content and the "Blog" block with the freshest posts.
 *
 * Read from the tables as they are: a category is shown when it is active and so is every ancestor (the rule the
 * category page and the home page apply), in the order of the home page's cards. Nothing here is invented or renamed,
 * and nothing touches the park's stock or bookings (ADR 0010). One query for the tree, one for the posts, per page.
 *
 * - `bar`: the first {@see BAR_SIZE} roots in the BAR's own order (P-558, config `menu.bar_place`), then `more` - the rest, behind "...";
 * - `tree`: all roots with their sub-sections; the roots named in `sites.prokat.menu.apart` go last, apart.
 *
 * P-451 (returned 24.10): the page the visitor stands on is passed in as the slug of its category (the layout knows it from the
 * route; null on any other page). Every node then says whether it IS that page (`current`) and whether the branch it heads must be
 * shown open (`open`): an ancestor of the current category, and the current one itself when it has sub-sections to look at.
 */
final class StorefrontMenu
{
    public const BAR_SIZE = 4;

    public const POSTS = 3;

    /**
     * @return array{bar: list<array<string, mixed>>, more: list<array<string, mixed>>, tree: list<array<string, mixed>>, apart: list<array<string, mixed>>, posts: list<array<string, mixed>>, blog: ?string}
     */
    /**
     * P-633: this was memoised in a static for a moment - the header of the solar theme asks the same
     * question the side catalogue asks - and the memo was taken out again the same hour. A static outlives
     * a REQUEST: the second page of a test (and of anything that serves two requests in one process) was
     * answered with the first page's shop, and `BlogPostFeaturedImageTest` caught it - a post whose picture
     * had just been cleared still had one. Three queries are cheaper than an answer that can be stale.
     */
    public static function for(string $locale, ?string $currentCategory = null): array
    {
        $roots = self::roots($locale, $currentCategory);
        $place = (array) config('sites.prokat.menu.bar_place', []);
        $apartSlugs = (array) config('sites.prokat.menu.apart', []);
        $apart = array_values(array_filter($roots, fn (array $root) => in_array($root['slug'], $apartSlugs, true)));
        $main = array_values(array_filter($roots, fn (array $root) => ! in_array($root['slug'], $apartSlugs, true)));

        // P-558: the bar has its own order: the catalogue's, but the roots named in config sites.prokat.menu.bar_place sit at their index.
        $barRoots = array_values(array_filter($roots, fn (array $root) => ! isset($place[$root['slug']])));
        $placed = array_filter($roots, fn (array $root) => isset($place[$root['slug']]));
        uasort($placed, fn (array $a, array $b) => $place[$a['slug']] <=> $place[$b['slug']]);
        foreach ($placed as $root) {
            array_splice($barRoots, min($place[$root['slug']], count($barRoots)), 0, [$root]);
        }

        $menu = [
            'bar' => array_slice($barRoots, 0, self::BAR_SIZE),
            'more' => array_slice($barRoots, self::BAR_SIZE),
            'tree' => $main,
            'apart' => $apart,
            'posts' => self::posts($locale),
            'blog' => config("sites.blogs.{$locale}.path") !== null ? StorefrontUrl::blog($locale) : null,
        ];

        return $menu;
    }

    /** @return list<array<string, mixed>> */
    private static function roots(string $locale, ?string $currentCategory): array
    {
        $active = CatalogueCategory::query()->with('translations')->where('is_active', true)
            ->orderByRaw('tree_order is null')->orderBy('tree_order')->orderBy('sort')->orderBy('id')->get();
        $byParent = $active->groupBy(fn (CatalogueCategory $category) => $category->parent_id ?? 0);

        $node = function (CatalogueCategory $category) use (&$node, $byParent, $locale, $currentCategory): array {
            $translation = $category->translations->firstWhere('locale', $locale) ?? $category->translations->first();

            $children = ($byParent->get($category->id) ?? collect())->map($node)->values()->all();
            $current = $currentCategory !== null && $category->slug === $currentCategory;

            return [
                'slug' => $category->slug,
                'name' => $translation?->name ?? $category->slug,
                // P-620 (the owner's review of 04.11): the name the SIDE CATALOGUE says, when the shop has
                // typed one - «Намети» beside the full «Прокат наметів». Null here is the ordinary state;
                // whoever prints it falls back to the full name, and the bar, the breadcrumbs and the
                // heading keep the full name whatever this holds.
                'short' => $translation?->short_name,
                // P-632 (the owner, 07.11): the sign the side catalogue draws beside the name, where the
                // shop has chosen one. `CategoryIcons::href` answers null for anything the list does not
                // know, so a value left behind by a removed drawing prints nothing instead of a hole.
                'icon' => CategoryIcons::href($category->icon),
                // P-643 (the owner, 08.11): a picture he uploaded for this section, which the side catalogue
                // draws INSTEAD of the glyph. Both are carried and the view chooses, so emptying the field
                // in the admin hands the section back to its glyph with nothing else to undo.
                'iconImage' => $category->icon_image === null || $category->icon_image === '' ? null : Storage::disk('public')->url($category->icon_image),
                'url' => StorefrontUrl::catalogue($locale, 'category', $category->slug),
                'current' => $current,
                'open' => $children !== [] && ($current || array_filter($children, fn (array $child) => $child['current'] || $child['open']) !== []),
                'children' => $children,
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
                // P-631: the picture of the post, where the owner has chosen one. Null is the ordinary
                // state and whoever prints the list shows the row without a thumbnail.
                'image' => $post->featured_image === null ? null : Storage::disk('public')->url($post->featured_image),
                'date' => $post->published_at === null ? null : Carbon::parse($post->published_at)->locale($locale)->translatedFormat('j F Y'),
                'datetime' => $post->published_at === null ? null : Carbon::parse($post->published_at)->format('Y-m-d'),
            ])->all();
    }
}
