<?php

namespace App\Modules\Sites\Http\Controllers\Prokat;

use App\Modules\Content\Models\BlogPost;
use App\Modules\Sites\Catalogue\HomePage;
use App\Modules\Sites\Seo\HomeJsonLd;
use App\Modules\Sites\Support\SolarLinks;
use App\Modules\Sites\Support\StorefrontUrl;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Storage;

/**
 * `/` and `/ru/` - the home page.
 *
 * P-326 built it on the shape of legacy's own. P-619 moves it to the owner's SOLAR design
 * (docs/design/solar-kit): a hero, the two dates, the popular categories, the three landings as «ready-made
 * sets», the products, how the rental works, the price table, the FAQ and the blog.
 *
 * What the design asked for and what we had to give it, named here because the mapping is the whole of this
 * controller's work:
 *
 *   categories  popular categories (P-326), with their own pictures
 *   kits        the three LANDINGS of P-326 - for a hike, for a weekend, for a group. We have no «kit» of
 *               our own: P-309 gave product SETS, and a set has no page to send anybody to. The landings
 *               are real pages that read as the design means. They carry no picture.
 *   products    the first product set (P-309), priced from the TARIFF for a named term (P-307, P-508) -
 *               never price times days - with our deposit (P-464) and the used price (P-507).
 *   articles    our blog (P-313). Its posts carry no picture either.
 *   faq         `home.faq.items`, the same source the structured data reads (Ukrainian only, as production).
 *   P-619 (owner, 03.11): the whole table is no longer built here - the home page shows a STRIP of
 *   prices and the table stands on the category pages (P-307), where a visitor is already choosing.
 *   links       {@see SolarLinks} - our routes, and a key simply absent where we have no page.
 *
 * Reads nothing about the park's stock or bookings - ADR 0010; `AvailabilityStaysBehindTheBackendTest`
 * keeps it so.
 */
class HomeController extends StorefrontController
{
    /** How many posts of the blog the design's two columns hold. */
    private const ARTICLES = 4;

    public function __invoke(Request $request): Response
    {
        $locale = app()->getLocale();
        $page = new HomePage($locale);

        $faq = Lang::has('home.faq.items', $locale, false) ? (array) __('home.faq.items', [], $locale) : [];
        $faqLink = StorefrontUrl::path($locale, (string) config("sites.landings.links.{$locale}.faq"));

        $collections = $page->collections();

        return $this->page($request, 'sites.prokat.home', '', [
            'socialKind' => 'home',
            'jsonLd' => HomeJsonLd::blocks($request->getSchemeAndHttpHost(), $locale, $faq),
            'solarLinks' => SolarLinks::of($locale),
            // P-629: the v3 frame names them `$v3Links`; the same addresses, under the name the frame that
            // P-630 will carry to the other pages uses.
            'v3Links' => SolarLinks::of($locale),
            'categories' => $page->popularCategories(),
            // P-629: v3 writes a second line under the name of a set. It is the landing's own text, which
            // the shop wrote (`home.intents.*`), and the controller stopped dropping it.
            'kits' => array_map(fn (array $intent) => ['name' => $intent['title'], 'url' => $intent['url'], 'caption' => $intent['text']], $page->intents()),
            'products' => $this->products($collections),
            'articles' => $this->articles($locale),
            'faq' => $faq === [] ? null : ['title' => (string) __('home.faq.title', [], $locale), 'items' => $faq, 'link' => $faqLink],
        ]);
    }

    /**
     * The cards of «Спорядження для ваших мандрівок», out of the first set that has anything in it.
     *
     * The rent is the tariff for a NAMED term, and the term travels with it: «за 2 доби» written over the
     * price of another one is exactly the quiet lie this project keeps paying for. Two days when the table
     * shows two, otherwise the shortest term that has a price.
     *
     * @param  list<array{slug: string, heading: string, products: list<array<string, mixed>>}>  $collections
     * @return list<array<string, mixed>>
     */
    private function products(array $collections): array
    {
        $set = $collections[0]['products'] ?? [];

        return array_values(array_map(function (array $product): array {
            $shown = array_filter((array) ($product['prices']['shown'] ?? []), fn ($price) => $price !== null);
            $days = array_key_exists(2, $shown) ? 2 : (int) (array_key_first($shown) ?? 0);

            return [
                // P-619 (the owner's review of 03.11, finding 8): the card needs the product's id, because
                // «обране» and «порівняння» are drawn by the storefront's own component and it names a
                // product by id (P-590/P-591).
                'id' => $product['id'],
                'name' => $product['name'],
                'url' => $product['url'],
                'image' => $product['image'],
                'rent' => $days === 0 ? null : (int) $shown[$days],
                'rent_days' => $days,
                'deposit' => $product['prices']['deposit'] ?? null,
                'buy' => $product['prices']['used'] ?? null,
                // P-478: a thing that is SOLD and not let out has no used price and no deposit - its own
                // price is the `sale` one, written by the storefront's one place for it. Without this it
                // stood on the home page with no price at all.
                'sale' => $product['prices']['sale'] ?? null,
                // P-629 (the owner, 06.11): and what a NEW piece costs, on a line of its own under the
                // used one. `sale` above is a different thing and must not be confused with it: that is
                // the price of a thing which is only SOLD (P-478); this is the first offer of a rentable
                // thing's new variants, the same offer «Що купити» lists on the product page.
                'new_from' => $product['new_from'] ?? null,
            ];
        }, array_slice($set, 0, 6)));
    }

    /**
     * The newest posts of this language's blog. The same reading the blog's own index makes, cut to what
     * the design's two columns hold; a blog that does not exist in this language gives none.
     *
     * @return list<array{name: string, url: string, image: null}>
     */
    private function articles(string $locale): array
    {
        $slug = (string) (config("sites.blogs.{$locale}.blog") ?? '');
        $posts = BlogPost::query()
            ->when($slug !== '', fn ($q) => $q->whereHas('blog', fn ($b) => $b->where('slug', $slug)))
            ->where('status', 'published')
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->limit(self::ARTICLES)
            ->get();

        return $posts->map(fn (BlogPost $post) => [
            'name' => (string) $post->title,
            'url' => StorefrontUrl::blog($locale, (string) $post->slug),
            // P-631: the picture of the post, where the owner has chosen one; the tile shows the kit's own
            // ground until he does.
            'image' => $post->featured_image === null ? null : Storage::disk('public')->url($post->featured_image),
        ])->all();
    }
}
