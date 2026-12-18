<?php

namespace App\Modules\Sites\Catalogue;

use App\Modules\Orders\Sale\NewForSale;
use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueCollection;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Sites\Support\ContentLocale;
use App\Modules\Sites\Support\StorefrontUrl;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Lang;

/**
 * P-326: what the home page lists. Ports the data side of the theme's `home.html`; the markup is ours.
 *
 * - **Scenario cards** - the three intent landings (P-321): address from `sites.landings.pages`, text
 *   from `lang/<locale>/home.php` (the card's own words, which are not the landing's `<h1>`).
 * - **Root categories** - legacy `home_categories_first_depth`: the published categories of depth 0.
 * - **Popular categories** - legacy `show_categories_on_homepage = selected`: the published categories,
 *   at any depth, whose `show_on_homepage` param is on (our column of the same name). Legacy's tree helper
 *   drops a category whose parent is not published (`shopViewHelper::categories()`), so does this.
 * - **Product sets** - `sites.prokat.home.collections`: the published products of the set, in the set's
 *   order, cut to the theme's limit. A set that does not exist is not printed (legacy's empty `else`).
 *
 * - **Service blocks** - legacy's `home_services`; the six texts and their sources are in
 *   {@see self::services()}.
 *
 * Order of both category lists (P-332): `tree_order` - legacy's nested-set `left_key`, the order the owner
 * arranged the tree in - NULL last (a category of ours with no legacy row: the repair category, which
 * therefore stays last among the roots; where it belongs in production's order is the owner's to say),
 * then `sort`, then id. `sort` is not legacy's and is not rewritten.
 *
 * Order of a set's products (P-332): the entry's `sort`, then the entry's `id`. Production shuffles the
 * set (`homepage_productset*_random` = 1); we do not, on purpose: a page that renders differently every
 * time cannot be compared with the snapshot, our only gauge, and cannot be cached. 7 of the 18 `promo`
 * entries have `sort` 0, so `sort` alone left their order to the engine.
 *
 * `bestsellers` (`homepage_productset1_id`) is a deliberate gap: production's `shop_set` holds `promo` and
 * `123` only (measured 2026-10-18), so legacy's `{if $hp_set1}` prints nothing and so do we. It is not a
 * lost block. Its heading in the theme is one Russian `<value>`; there is no Ukrainian one anywhere, and a
 * set with no heading in the page's language is not printed rather than printed under a foreign one.
 * Reads nothing about the park's stock or bookings - ADR 0010.
 */
final class HomePage
{
    /** The template caps a set here, and a limit of 0 means "the cap" (`$hp_set_default_limit`). */
    private const SET_CAP = 50;

    public function __construct(private readonly string $locale) {}

    /** @return list<array{url: string, title: string, text: string}> */
    public function intents(): array
    {
        $cards = [];
        foreach (array_keys((array) config('sites.landings.pages')) as $kind) {
            [$title, $text] = (array) __('home.intents.'.$kind, [], $this->locale);
            $cards[] = [
                'url' => StorefrontUrl::path($this->locale, (string) config("sites.landings.pages.{$kind}.slug.{$this->locale}")),
                'title' => $title,
                'text' => $text,
            ];
        }

        return $cards;
    }

    /**
     * The three service blocks, in the order of the page: rules, payment, FAQ. Source of each text, named:
     *
     * 1. rules - Russian: `theme.xml` `<setting>` `homepage_bullet_1_title` / `_body`. Ukrainian: hard-coded
     *    in `home.html` lines 8-17, in the `stripos($wa->locale(), 'uk') === 0` branch (the theme's settings
     *    hold Russian only); the link likewise (`/pravila-prokatu-ta-kompensatsya/` replaces the setting's
     *    `/ru/...`). The theme's `<locales>` has no entry for this block.
     * 2. payment - the same two places. The link is NOT the setting `homepage_bullet_2_link`, which the
     *    template ignores: it is `$payment_page_url` (`/dostavka-ta-oplata/`, `/ru/dostavka-i-oplata/`).
     *    The Ukrainian body is `home.html`'s "Готівкою, на картку"; `theme.xml` `<locales>` (msgid
     *    "Cash, card") says "на карту". Production shows `home.html`'s, whose assignment runs later, and so
     *    do we - the two sources disagree.
     * 3. FAQ - both languages from `theme.xml` `<locales>`, the msgids `homepage_bullet_3_link`, `_title`,
     *    `_body`, `_body2` (the include `home.faq-head.html`). No `<setting>` holds a value for it.
     *
     * Icons: not ported. The theme's `homepage_bullets_type` is `image_icons` and every `_icon_img` is empty,
     * so production draws an SVG inlined in the template; the `icon_fa` classes (`fa-truck`...) never reach
     * the page. The texts live in `lang/<locale>/home.php`, `services`.
     *
     * @return list<array{title: string, body: string, body2: ?string, url: string}>
     */
    public function services(): array
    {
        $links = (array) config("sites.landings.links.{$this->locale}");
        $slugs = ['rules' => $links['rules'], 'payment' => $links['delivery'], 'faq' => $links['faq']];
        $cards = [];
        foreach ($slugs as $key => $slug) {
            $text = (array) __('home.services.'.$key, [], $this->locale);
            $cards[] = [
                'title' => $text['title'],
                'body' => $text['body'],
                'body2' => $text['body2'] ?? null,
                'url' => StorefrontUrl::path($this->locale, (string) $slug),
            ];
        }

        return $cards;
    }

    /** @return list<array{name: string, url: string, image: mixed}> */
    public function rootCategories(): array
    {
        return $this->categoryCards(fn (Collection $served) => $served->whereNull('parent_id'));
    }

    /** @return list<array{name: string, url: string, image: mixed}> */
    public function popularCategories(): array
    {
        return $this->categoryCards(fn (Collection $served) => $served->where('show_on_homepage', true));
    }

    /**
     * @return list<array{slug: string, heading: string, products: list<array<string, mixed>>}> the sets that exist and hold a product
     */
    public function collections(): array
    {
        $blocks = [];
        foreach ((array) config('sites.prokat.home.collections') as $set) {
            $collection = CatalogueCollection::query()->where('slug', $set['slug'])->first();
            if ($collection === null) {
                continue;
            }

            // No heading in this language: not printed, never under another language's words.
            if (! Lang::has('home.collections.'.$set['slug'], $this->locale, false)) {
                continue;
            }

            $limit = (int) $set['limit'];
            $limit = $limit > self::SET_CAP || $limit === 0 ? self::SET_CAP : $limit;

            $ids = $collection->entries()->orderBy('id')->with('product')->get()
                ->filter(fn ($entry) => $entry->product?->is_published)
                ->pluck('catalogue_product_id')
                ->unique()
                ->take($limit)
                ->values();
            if ($ids->isEmpty()) {
                continue;
            }

            $loaded = CatalogueProduct::query()->with(['translations', 'variants', 'images', 'tariff.tiers'])->whereIn('id', $ids)->get()->keyBy('id');
            $blocks[] = [
                'slug' => $set['slug'],
                'heading' => (string) __('home.collections.'.$set['slug'], [], $this->locale),
                'products' => $ids->map(fn (int $id) => [
                    'name' => $this->name($loaded[$id]->translations) ?? $loaded[$id]->slug,
                    // P-590/591: a card is named by its id on the guest lists, so every builder of one gives it.
                    'id' => $id,
                    'url' => StorefrontUrl::catalogue($this->locale, 'product', $loaded[$id]->slug),
                    'image' => $loaded[$id]->images->first(),
                    'prices' => ProductCards::pricesOf($loaded[$id]),
                    // P-629 (the owner, 06.11): the card of the home page also names what a NEW piece
                    // costs, and it must be the same offer the product page lists under «Що купити»
                    // - NewForSale, with its stock and its sanity rule (P-483, P-570), not merely the
                    // cheapest new variant. It is asked HERE and not in CardPrices on purpose: that
                    // class serves every category listing too, and the question costs a query per
                    // product. The home shows six.
                    'new_from' => CardPrices::whole(NewForSale::offersOf($loaded[$id])->first()?->price),
                ])->all(),
            ];
        }

        return $blocks;
    }

    /**
     * @param  callable(Collection<int, CatalogueCategory>): Collection<int, CatalogueCategory>  $pick
     * @return list<array{name: string, url: string, image: mixed}>
     */
    private function categoryCards(callable $pick): array
    {
        $active = CatalogueCategory::query()->with(['translations', 'image'])->where('is_active', true)
            ->orderByRaw('tree_order is null')->orderBy('tree_order')->orderBy('sort')->orderBy('id')->get()->keyBy('id');
        // Every ancestor must be published too, as the category page itself requires (the depth cap only
        // guards against a parent cycle, which the data never has).
        $served = $active->filter(function (CatalogueCategory $category) use ($active) {
            for ($node = $category, $depth = 0; $node->parent_id !== null; $node = $active->get($node->parent_id), $depth++) {
                if (! $active->has($node->parent_id) || $depth > 20) {
                    return false;
                }
            }

            return true;
        });

        return $pick($served)->map(fn (CatalogueCategory $category) => [
            'name' => $this->name($category->translations) ?? $category->slug,
            'url' => StorefrontUrl::catalogue($this->locale, 'category', $category->slug),
            'image' => $category->image,
            // P-629: v3 draws a line under the name. It is the category's OWN summary where the shop has
            // written one, in this language, and nothing where it has not - a sentence made up here would
            // be content invented by the template.
            'detail' => $this->summary($category->translations),
        ])->values()->all();
    }

    /** The name in the page's language, else any other one (as the other pages do). */
    private function name(Collection $translations): ?string
    {
        return ContentLocale::row($translations, $this->locale)?->name;
    }

    /**
     * P-629: the summary of a category IN THIS LANGUAGE, and no fallback to the other one - a Ukrainian
     * sentence under a Russian name is worse than no sentence (P-312 keeps the two apart everywhere else).
     */
    private function summary(Collection $translations): ?string
    {
        $summary = trim((string) $translations->firstWhere('locale', $this->locale)?->summary);

        return $summary === '' ? null : $summary;
    }
}
