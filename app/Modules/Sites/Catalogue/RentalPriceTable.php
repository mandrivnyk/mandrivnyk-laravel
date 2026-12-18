<?php

namespace App\Modules\Sites\Catalogue;

use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\RentalTariffTier;
use App\Modules\Rental\Pricing\Tariff;
use App\Modules\Sites\Support\ContentLocale;
use App\Modules\Sites\Support\StorefrontUrl;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * P-307: the rental price table under a category's product list. Ports
 * `shopProkatPlugin::showProkatPricesTable($category.id)` (shopProkat.plugin.php:925-1090).
 *
 * **Who is in it.** The category itself and its *direct* children, and in each only the products
 * whose canonical category it is (legacy `t3.category_id`), not every product linked to it: a
 * product sits in the table once, under its own category. A product is in when it is published
 * (`p.status > 0`), let out for rent (`shop_prokat.enabled > 0`, here `is_rentable`) and its
 * day-1 price is above zero (`price_1 > 0`). The eight tariffs without a single tier fail that
 * last test, so they drop out; only one of them is published (measured 2026-10-17).
 *
 * **What is in a row.** Days 1 to 7, never more: the legacy loop is `for ($day = 1; $day <= 7;
 * $day++)` and there is no `price_8`. The price of day N is the tariff's step N, the same rule
 * as `shopProkatPricing::unitPrice` (`price_N` for N up to 14) and {@see Tariff::priceForDay()}.
 * Whole hryvnias (owner's rule of 2026-10-02). A day without a price prints a dash, where legacy
 * printed `0 грн`: the data has no such case (179 of 187 tariffs hold all seven days, the other 8
 * hold none), so the choice cannot be seen today.
 *
 * **Deposit (P-391).** The last column, as legacy's `price_table_show_deposit` = 1 (production). The
 * number is the card's own, {@see CardPrices::of()}['deposit'], not a second calculation. P-464: that
 * is the deposit rule of legacy (own value, else the used price, else the new one), which is what
 * legacy's table computed (`shopProkatProductPolicy::depositPrice()`, `shopProkat.plugin.php:1049-1053`);
 * until P-464 the card gave the new variant's price, the number the owner chose on 20.10 without
 * knowing it differed from the page's. A product without one prints a dash, never `0 грн`.
 *
 * **Header and exclusion follow the code (P-391, ADR 0034).** The header is printed once on top and
 * again before every `repeat_header_every`-th product (`shopProkat.plugin.php:1031-1033`); legacy has
 * no header at the end of the table (no `$output .= $tableHead` anywhere), so neither do we. The excluded
 * category gives no table (`:940-943`) and is skipped as a block (`:1022-1024`).
 *
 * **Settings.** Legacy keeps them in the plugin's settings, which are not carried over; the
 * production values (dump of 2026-09-14, `price_table_*`) live in `config('sites.prokat.price_table')`.
 *
 * **Order of the blocks (P-407).** Legacy reads `SELECT * FROM shop_category ORDER BY sort_price_table`
 * (shopProkat.plugin.php:991), an integer the manager sets per category, and walks the result
 * keeping the category and its direct children (:1017-1021). Here the value is `price_table_order`
 * (carried by `rental:catalogue:import`, and checked by its reconciliation). The rule, in words:
 * 1. the category itself first (P-391; legacy has no such rule, it sorts the category among its
 *    children by value, and in production only ties at 1000 could put a child ahead of it);
 * 2. then the children by `price_table_order`, smallest first;
 * 3. a child with NO value (null: made by hand after the import) after every child that has one;
 * 4. equal values, and several without a value, by the category's id. Legacy leaves a tie to the
 *    engine (production has 4 values shared by 2 to 36 categories, measured 2026-10-21).
 * Rules 3 and 4 are ours: legacy's column is never null in production and has a default of 100.
 *
 * **The home page (P-456).** Legacy's `home.html` calls `showProkatPricesTable()` with no category: the
 * filter is off and every category that is not excluded is a block, in the same order (`sort_price_table`),
 * under the same minimum. Here that is `new RentalPriceTable(null, $locale)`: same class, same rule.
 * Legacy wraps the call in `{if !$wa->isMobile()}`; we have no device detection, so every visitor gets it.
 *
 * **Not ported:** the 24-hour file cache (`price-table-v9-*`; the build time is measured in P-391, no cache).
 * Nothing here reads the park's stock or bookings (ADR 0010).
 */
final class RentalPriceTable
{
    public const DAYS = 7;

    public function __construct(private readonly ?CatalogueCategory $category, private readonly string $locale) {}

    /**
     * @return ?array{
     *     groups: list<array{name: string, url: string, rows: list<array{name: string, url: string, prices: list<?int>, deposit: ?int, head_before: bool}>}>,
     *     count: int, collapsible: bool
     * } null when the table is not shown (excluded category, or fewer products than the minimum)
     */
    public function build(): ?array
    {
        $settings = (array) config('sites.prokat.price_table');

        if ($this->category !== null && in_array($this->category->slug, (array) ($settings['excluded_categories'] ?? []), true)) {
            return null;
        }

        $categories = CatalogueCategory::query()
            ->with('translations')
            ->where(fn ($q) => $this->category === null
                ? $q->where('is_active', true)->whereNotIn('slug', CategoryListing::closedSlugs())
                : $q->where('id', $this->category->id)->orWhere(
                    fn ($q) => $q->where('parent_id', $this->category->id)
                        ->where('is_active', true)
                        ->whereNotIn('slug', CategoryListing::closedSlugs()),
                ))
            ->get()
            ->sortBy([
                fn ($a, $b) => ($b->id === $this->category?->id) <=> ($a->id === $this->category?->id),
                fn ($a, $b) => ($a->price_table_order === null) <=> ($b->price_table_order === null),
                ['price_table_order', 'asc'],
                ['id', 'asc'],
            ])
            ->values();

        $products = CatalogueProduct::query()
            ->with(['translations', 'variants', 'tariff.tiers' => fn ($q) => $q->whereBetween('day', [1, self::DAYS])])
            ->where('is_published', true)
            ->where('is_rentable', true)
            ->whereIn('catalogue_category_id', $categories->pluck('id'))
            ->whereHas('tariff.tiers', fn ($q) => $q->where('day', 1)->where('price', '>', 0))
            ->get();

        $sorts = DB::table('catalogue_category_product')
            ->whereIn('catalogue_category_id', $categories->pluck('id'))
            ->whereIn('catalogue_product_id', $products->pluck('id'))
            ->get()
            ->mapWithKeys(fn ($link) => [$link->catalogue_category_id.'-'.$link->catalogue_product_id => (int) $link->sort]);

        $categories = $categories->reject(fn ($c) => in_array($c->slug, (array) ($settings['excluded_categories'] ?? []), true))->values();

        $every = (int) ($settings['repeat_header_every'] ?? 0);
        $count = 0;
        $groups = [];

        foreach ($categories as $category) {
            $rows = [];
            $inCategory = $products->where('catalogue_category_id', $category->id)
                ->sortBy([fn ($a, $b) => ($sorts[$category->id.'-'.$a->id] ?? 0) <=> ($sorts[$category->id.'-'.$b->id] ?? 0), ['id', 'asc']]);

            foreach ($inCategory as $product) {
                $rows[] = [
                    'name' => $this->translated($product->translations, 'name') ?? $product->slug,
                    'url' => StorefrontUrl::catalogue($this->locale, 'product', $product->slug),
                    'prices' => $this->prices($product->tariff->tiers),
                    'deposit' => CardPrices::of($product)['deposit'],
                    'head_before' => $every > 0 && $count > 0 && $count % $every === 0,
                ];
                $count++;
            }

            if ($rows !== []) {
                $groups[] = [
                    'name' => $this->translated($category->translations, 'name') ?? $category->slug,
                    'url' => StorefrontUrl::catalogue($this->locale, 'category', $category->slug),
                    'rows' => $rows,
                ];
            }
        }

        $minimum = (int) ($settings['minimum_products'] ?? 0);
        if ($count < $minimum) {
            return null;
        }

        return ['groups' => $groups, 'count' => $count, 'collapsible' => $count > $minimum];
    }

    /**
     * @param  EloquentCollection<int, RentalTariffTier>  $tiers
     * @return list<?int>
     */
    private function prices(EloquentCollection $tiers): array
    {
        $tariff = new Tariff($tiers->pluck('price', 'day')->all(), tierCount: self::DAYS);
        $prices = [];
        for ($day = 1; $day <= self::DAYS; $day++) {
            $price = $tariff->priceForDay($day);
            $prices[] = $price > 0 ? (int) round($price) : null;
        }

        return $prices;
    }

    /** @param Collection<int, Model> $translations */
    private function translated(Collection $translations, string $field): ?string
    {
        $row = ContentLocale::row($translations, $this->locale);

        return $row?->{$field};
    }
}
