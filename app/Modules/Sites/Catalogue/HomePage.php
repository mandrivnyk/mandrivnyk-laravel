<?php

namespace App\Modules\Sites\Catalogue;

use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueCollection;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Sites\Support\StorefrontUrl;
use Illuminate\Support\Collection;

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
 * Order of both category lists: `sort`, then id. Legacy's is the nested-set `left_key`, which is not
 * carried over, so the order of the roots and of a few popular categories differs from production's
 * (see the P-326 report). Reads nothing about the park's stock or bookings - ADR 0010.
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

            $limit = (int) $set['limit'];
            $limit = $limit > self::SET_CAP || $limit === 0 ? self::SET_CAP : $limit;

            $ids = $collection->entries()->with('product')->get()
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
                    'url' => StorefrontUrl::catalogue($this->locale, 'product', $loaded[$id]->slug),
                    'image' => $loaded[$id]->images->first(),
                    'prices' => CardPrices::of($loaded[$id]),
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
        $active = CatalogueCategory::query()->with(['translations', 'image'])->where('is_active', true)->orderBy('sort')->orderBy('id')->get()->keyBy('id');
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
        ])->values()->all();
    }

    /** The name in the page's language, else any other one (as the other pages do). */
    private function name(Collection $translations): ?string
    {
        return ($translations->firstWhere('locale', $this->locale) ?? $translations->first())?->name;
    }
}
