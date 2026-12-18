<?php

namespace App\Modules\Sites\Seo;

use App\Modules\Content\Models\Blog;
use App\Modules\Content\Models\BlogPost;
use App\Modules\Content\Models\StaticPage;
use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Sites\Catalogue\CategoryListing;
use App\Modules\Sites\Support\ContentLocale;
use App\Modules\Sites\Support\Hreflang;
use App\Modules\Sites\Support\StorefrontUrl;

/**
 * P-336: the addresses the storefront gives to search engines (`/sitemap.xml`), built from OUR data - never a
 * copy of production's file, which is on the old language scheme (`/ua/...`) and would list 226 addresses we
 * answer 301.
 *
 * **Only what the storefront answers 200 with**, one record per address of each language: the home pages, the
 * six landings, the visible categories (active with every ancestor active, not one of the closed two), the
 * published products, the published static pages (a hidden one answers 404, so it is not here) and the published
 * posts of the public blogs. A retired address, a renamed slug, `?page=2` and the probe page are not listed.
 *
 * **The form is production's:** `<urlset>` with the `xhtml` namespace and an `xhtml:link` per language plus
 * `x-default` where the page prints them. Production's file has no `<priority>`, `<changefreq>` or `<lastmod>`
 * (0 of 443 records each, measured 2026-10-17), so neither does this one. The `hreflang` set is
 * {@see Hreflang::for()} - the very set the page prints, not a second rule: a page that prints none (the privacy
 * policy, two posts) has none here either.
 */
final class Sitemap
{
    /**
     * @return list<array{path: string, alternates: ?array<string, string>}> alternates: hreflang => path
     */
    public static function entries(): array
    {
        $entries = [];
        $add = function (array $paths, ?array $own = null) use (&$entries): void {
            $set = Hreflang::for($paths, '');
            foreach ($own ?? $paths as $path) {
                $entries[] = ['path' => $path, 'alternates' => $set];
            }
        };

        $add(StorefrontUrl::inEveryLocale());

        foreach ((array) config('sites.landings.pages') as $page) {
            $paths = [];
            foreach (ContentLocale::withOwnPages() as $locale) {
                $paths[$locale] = StorefrontUrl::path($locale, (string) $page['slug'][$locale]);
            }
            $add($paths);
        }

        // P-677: a catalogue record is listed in the languages it is REALLY translated into - uk and
        // ru always (the language guard keeps them so), de and en only where a name exists. An
        // address that merely borrows Ukrainian words is not offered to an index as a page.
        foreach (self::visibleCategories() as $category) {
            $add(StorefrontUrl::inLocales(ContentLocale::advertisedIn($category->translations), 'category/'.$category->slug));
        }

        foreach (CatalogueProduct::query()->where('is_published', true)->orderBy('id')->with('translations')->get() as $product) {
            $add(StorefrontUrl::inLocales(ContentLocale::advertisedIn($product->translations), 'product/'.$product->slug));
        }

        foreach (StaticPage::query()->where('is_published', true)->orderBy('id')->with('translations')->get() as $page) {
            $paths = [];
            foreach (ContentLocale::served() as $locale) {
                $own = $page->translations->firstWhere('locale', $locale);
                if ($own !== null && trim((string) $own->name) !== '') {
                    $paths[$locale] = StorefrontUrl::path($locale, rtrim($own->slug, '/'));
                }
            }
            $add($paths);
        }

        $indexes = [];
        foreach (array_keys((array) config('sites.blogs')) as $locale) {
            $indexes[$locale] = StorefrontUrl::blog($locale);
        }
        foreach ((array) config('sites.blogs') as $locale => $config) {
            $blog = Blog::query()->where('slug', $config['blog'])->where('locale', $locale)->where('status', 'public')->first();
            if ($blog === null) {
                continue;
            }
            $entries[] = ['path' => $indexes[$locale], 'alternates' => Hreflang::for($indexes, '')];
            /** @var BlogPost $post */
            foreach ($blog->posts()->where('status', 'published')->orderBy('id')->get() as $post) {
                $pair = BlogPostPair::for($post, $locale);
                $entries[] = [
                    'path' => StorefrontUrl::blog($locale, $post->slug),
                    'alternates' => $pair === null ? null : Hreflang::for($pair, ''),
                ];
            }
        }

        return $entries;
    }

    /**
     * Slugs of the categories the storefront shows: the rule of CategoryController (active with every
     * ancestor active; the two closed ones answer 301 to their parent).
     *
     * P-677: the rows themselves now, not their slugs - the sitemap needs each one's translations to
     * know which languages it is a page in.
     *
     * @return list<CatalogueCategory>
     */
    private static function visibleCategories(): array
    {
        $all = CatalogueCategory::query()->orderBy('id')->with('translations')->get()->keyBy('id');
        $closed = CategoryListing::closedSlugs();
        $visibleOnes = [];
        foreach ($all as $category) {
            if (in_array($category->slug, $closed, true)) {
                continue;
            }
            $visible = true;
            for ($node = $category, $depth = 0; $node !== null; $node = $node->parent_id === null ? null : $all->get($node->parent_id), $depth++) {
                if (! $node->is_active || $depth > 20) {
                    $visible = false;
                    break;
                }
            }
            if ($visible) {
                $visibleOnes[] = $category;
            }
        }

        return $visibleOnes;
    }

    /**
     * @param  string  $root  scheme and host the request came to
     */
    public static function xml(string $root): string
    {
        $root = rtrim($root, '/');
        $out = '<?xml version="1.0" encoding="UTF-8"?>'."\n"
            .'<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:xhtml="http://www.w3.org/1999/xhtml">'."\n";

        foreach (self::entries() as $entry) {
            $out .= "  <url>\n    <loc>".self::escape($root.$entry['path'])."</loc>\n";
            foreach ($entry['alternates'] ?? [] as $hreflang => $path) {
                $out .= '    <xhtml:link rel="alternate" hreflang="'.self::escape($hreflang).'" href="'.self::escape($root.$path)."\"/>\n";
            }
            $out .= "  </url>\n";
        }

        return $out."</urlset>\n";
    }

    private static function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_XML1, 'UTF-8');
    }
}
