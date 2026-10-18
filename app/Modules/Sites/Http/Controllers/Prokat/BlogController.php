<?php

namespace App\Modules\Sites\Http\Controllers\Prokat;

use App\Modules\Content\Models\Blog;
use App\Modules\Content\Models\BlogPost;
use App\Modules\Sites\Seo\BlogPostJsonLd;
use App\Modules\Sites\Seo\BlogPostMeta;
use App\Modules\Sites\Seo\BlogPostPair;
use App\Modules\Sites\Support\RenamedBlogPosts;
use App\Modules\Sites\Support\StorefrontUrl;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * P-320: the blog of a language - its index (`/news/`, `/turistichniy-prokat-mandrivnyk/`) and a post
 * (`<index>/<slug>/`).
 *
 * **The language is the route's.** A blog has one language and lives at its own root address with no
 * language prefix, the Russian one too (the snapshot has no blog address under `/ru/`); a departure
 * from ADR 0009's prefix rule. `routes/prokat.php` registers the pair of routes once per entry of
 * `config('sites.blogs')` and the locale middleware sets the language, as for every other page.
 *
 * **A pair is named in the data, or there is none.** The two blogs' indexes are translations of each other
 * (legacy `head.html` says so and prints it), so the index prints the set. A post is paired with the post of
 * the other blog that its own params name (P-328: `seo_hreflang_uk`/`seo_hreflang_ru`, see {@see BlogPostPair});
 * it then prints the set and its language switch leads to that post. A post with no pair (2 of the 14 in the dump
 * of 2026-10-17) prints no `hreflang` and its switch holds its own language only: no pair is made from a slug and
 * the other blog's index is not put in its place.
 *
 * **Comments are not shown and not taken.** All 10 of legacy's are `deleted` and legacy's storefront
 * hides those; the page has no list and no form.
 *
 * **Structured data (P-360):** a post prints the one `BlogPosting` block of the blog ({@see BlogPostJsonLd}) and
 * not the shop's organisation block - the snapshot gives it four types, not twelve.
 *
 * The post slug is looked up the way the column looks things up (blind to case), then compared byte
 * for byte; another spelling answers 301 to the stored one - the rule of products, categories and
 * static pages. Only `published` posts of a `public` blog exist for the storefront.
 *
 * The text is printed as stored, with legacy's one theme rule (`page.html`/`post.html`): the title is
 * the only `<h1>`, so an `<h1>` inside the text becomes `<h2>`. Legacy runs the text through Smarty
 * only when `can_use_smarty` is on; the blog app's config has it off, so nothing is evaluated.
 *
 * The list is not paged: legacy shows 10 posts to a page, and each blog has 6 (7 in the snapshot).
 * Paging arrives with the first blog that has more.
 */
class BlogController extends StorefrontController
{
    public function index(Request $request): Response
    {
        $locale = app()->getLocale();
        $blog = $this->blog($locale);
        if ($blog === null) {
            return NotFoundController::response($request);
        }

        $posts = $blog->posts()
            ->where('status', 'published')
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->get()
            ->map(fn (BlogPost $post) => [
                'title' => $post->title,
                'href' => StorefrontUrl::blog($locale, $post->slug),
                'date' => self::moment($post->published_at)?->locale($locale)->translatedFormat('j F Y'),
                'datetime' => self::moment($post->published_at)?->format('Y-m-d'),
                'text' => self::text($post->body_before_cut ?? $post->body),
                'cut' => $post->body_before_cut !== null,
                'label' => $post->cut_link_label,
            ]);

        // The two indexes are each other's translation, so both are given and the set is printed.
        $paths = [];
        foreach (array_keys((array) config('sites.blogs')) as $other) {
            $paths[$other] = StorefrontUrl::blog($other);
        }

        return $this->pageAt($request, 'sites.prokat.blog-index', $paths, [
            'title' => __('sites.blog.title'),
            'description' => __('sites.blog.description'),
            'heading' => __('sites.blog.h1'),
            'posts' => $posts,
        ]);
    }

    public function post(Request $request, string $slug): Response|RedirectResponse
    {
        $locale = app()->getLocale();
        $blog = $this->blog($locale);
        $post = $blog?->posts()->where('status', 'published')->where('slug', $slug)->first();

        if ($post === null) {
            // P-329: a retired slug of a renamed post - one named hop, only while the target is served.
            $to = RenamedBlogPosts::movedTo($locale, $slug);
            $moved = $to !== null ? $blog?->posts()->where('status', 'published')->where('slug', $to)->first() : null;

            return $moved !== null ? $this->redirectToPost($request, $locale, $moved->slug) : NotFoundController::response($request);
        }

        if ($post->slug !== $slug) {
            return $this->redirectToPost($request, $locale, $post->slug);
        }

        $meta = BlogPostMeta::for($post->title, $post->meta_title, $post->meta_description, $post->body, $post->body_before_cut);

        $pair = BlogPostPair::for($post, $locale);

        return $this->pageAt($request, 'sites.prokat.blog-post', $pair ?? [$locale => StorefrontUrl::blog($locale, $post->slug)], [
            'title' => $meta['title'],
            'description' => $meta['description'],
            'heading' => $post->title,
            'date' => self::moment($post->published_at)?->locale($locale)->translatedFormat('j F Y'),
            'datetime' => self::moment($post->published_at)?->format('Y-m-d\TH:i'),
            'content' => self::text($post->body),
            'indexHref' => StorefrontUrl::blog($locale),
            'jsonLd' => [BlogPostJsonLd::block($request->getSchemeAndHttpHost(), $locale, StorefrontUrl::blog($locale, $post->slug), $post->title, $meta['description'], $post->published_at, $post->author_name)],
        ], hreflang: $pair !== null);
    }

    private function redirectToPost(Request $request, string $locale, string $slug): RedirectResponse
    {
        $query = $request->getQueryString();

        return redirect()->to(
            $request->getSchemeAndHttpHost().StorefrontUrl::blog($locale, $slug).($query !== null ? '?'.$query : ''),
            301,
        );
    }

    private function blog(string $locale): ?Blog
    {
        return Blog::query()
            ->where('slug', (string) config("sites.blogs.{$locale}.blog"))
            ->where('locale', $locale)
            ->where('status', 'public')
            ->first();
    }

    /** The column is read as the string the importer wrote (the model casts nothing, and P-313's idempotency counts on it). */
    private static function moment(mixed $value): ?CarbonImmutable
    {
        return $value === null ? null : CarbonImmutable::parse((string) $value);
    }

    private static function text(string $html): string
    {
        return (string) preg_replace(['~<h1([^>]*)>~i', '~</h1>~i'], ['<h2$1>', '</h2>'], $html);
    }
}
