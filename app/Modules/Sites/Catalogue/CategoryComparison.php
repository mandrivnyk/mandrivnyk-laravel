<?php

namespace App\Modules\Sites\Catalogue;

use App\Modules\Rental\Models\CatalogueAttributeValue;
use App\Modules\Rental\Models\CatalogueProduct;
use Illuminate\Support\Facades\DB;

/**
 * P-480: the table that compares the SUBCATEGORIES of a section by numbers (production: "Порівняння наметів" on category 40,
 * "Порівняння спальників за температурою" on 42). Ports legacy `shopProkatCategoryHub::summary()` and `row()`; the heading,
 * the columns and the words are in `lang/uk/category_seo.php` (`hub.<id>.compare`), the binding to a section is
 * {@see CategorySeo::BLOCKS}.
 *
 * **Which products count** - legacy's join, column for column:
 *  - the subcategory's MEMBERS through `catalogue_category_product` (not the `catalogue_category_id` column of a product, which
 *    parts from the link: "Тенти, шатри" is 1 product by the column and 5 by the link);
 *  - `p.status > 0` is `is_published`; `sp.enabled > 0` is `is_rentable`;
 *  - `sp.price_1 > 0` is a tier of day 1 with a price above zero. A product without it is not in the table AT ALL, and a
 *    subcategory left with none gets NO ROW (legacy `if (empty($byCategory[$id])) continue;`) - not an empty cell.
 *
 * **The cells.** Models: the count that passed. Day: least-most of tier 1. Weekend: the least tier 2 above zero, printed
 * "від N". Weight: least-most of {@see ProductWeight::kilograms()}. Comfort: the least-most of the characteristic
 * `temperatura_c_comfort`, read as legacy `parseTemperature()` reads it. An empty cell prints a dash, as the theme does.
 *
 * **The order of the rows** is legacy's: the order of `$category.subcategories`, the nested set's `left_key`, which is not carried
 * over (see {@see CategoryListing}). It is not our `sort` (0 in all seven tent subcategories), so it is named here by `legacy_id`
 * ({@see self::ORDER}); a subcategory not named goes after them in the listing's own order.
 */
final class CategoryComparison
{
    /** parent legacy_id => its subcategories' legacy_ids in production's table order (`left_key`, legacy db read 2026-10-26). */
    public const ORDER = [
        40 => [118, 115, 116, 117, 106, 119, 105],
        42 => [104, 103],
    ];

    public const COMFORT = 'temperatura_c_comfort';

    /**
     * @param  list<array{id: int, legacy_id: ?int, name: string, url: string}>  $subcategories  as the page lists them
     * @return list<array{name: string, url: string, models: string, weight: string, day: string, weekend: string, comfort: string}>
     */
    public static function rows(int $parentLegacyId, array $subcategories): array
    {
        if ($subcategories === []) {
            return [];
        }

        $links = DB::table('catalogue_category_product as link')
            ->join('catalogue_products as product', 'product.id', '=', 'link.catalogue_product_id')
            ->whereIn('link.catalogue_category_id', array_column($subcategories, 'id'))
            ->where('product.is_published', true)
            ->where('product.is_rentable', true)
            ->get(['link.catalogue_category_id as category_id', 'link.catalogue_product_id as product_id']);

        $products = CatalogueProduct::query()
            ->with([
                'tariff.tiers',
                'attributeValues' => fn ($values) => $values
                    ->whereNull('catalogue_product_variant_id')
                    ->whereHas('attribute', fn ($attribute) => $attribute->whereIn('code', [...ProductWeight::CODES, self::COMFORT]))
                    ->with(['attribute', 'option']),
            ])
            ->whereIn('id', $links->pluck('product_id')->unique()->all())
            ->get()->keyBy('id');

        $order = array_flip(self::ORDER[$parentLegacyId] ?? []);
        $subcategories = collect($subcategories)->values()
            ->sortBy(fn (array $sub, int $i) => [$order[$sub['legacy_id']] ?? PHP_INT_MAX, $i])
            ->values()->all();

        $rows = [];
        foreach ($subcategories as $sub) {
            $days = $weekends = $weights = $comforts = [];
            foreach ($links->where('category_id', $sub['id']) as $link) {
                $product = $products[$link->product_id] ?? null;
                $tiers = $product?->tariff?->tiers->pluck('price', 'day');
                $day = (float) ($tiers[1] ?? 0);
                if ($day <= 0) {
                    continue;
                }
                $days[] = (int) round($day);
                $weekend = (float) ($tiers[2] ?? 0);
                if ($weekend > 0) {
                    $weekends[] = (int) round($weekend);
                }
                if (($kg = ProductWeight::kilograms($product)) !== null) {
                    $weights[] = $kg;
                }
                if (($t = self::comfort($product)) !== null) {
                    $comforts[] = $t;
                }
            }
            if ($days === []) {
                continue;
            }

            $rows[] = [
                'name' => $sub['name'],
                'url' => $sub['url'],
                'models' => (string) count($days),
                'weight' => $weights === [] ? '' : self::range(min($weights), max($weights)).' '.__('sites.card.kg'),
                'day' => self::range(min($days), max($days)),
                'weekend' => $weekends === [] ? '' : (string) min($weekends),
                'comfort' => $comforts === [] ? '' : self::temperatures(min($comforts), max($comforts)),
            ];
        }

        return $rows;
    }

    /** Legacy `parseTemperature()`: free text ("+10", "-18", "−5"); anything without a number is ignored, not read as zero. */
    private static function comfort(CatalogueProduct $product): ?int
    {
        $value = $product->attributeValues->first(fn (CatalogueAttributeValue $v) => $v->attribute->code === self::COMFORT && $v->option !== null);
        if ($value === null) {
            return null;
        }
        $text = str_replace(['−', '–'], '-', trim((string) $value->option->value));
        if (! preg_match('/^([+-]?)\s*(\d+)/u', $text, $m)) {
            return null;
        }

        return $m[1] === '-' ? -(int) $m[2] : (int) $m[2];
    }

    /** Legacy `formatRange()`: one number when they are within 0.005, else min-max with an en dash; a decimal comma, no trailing zeros. */
    private static function range(float|int $min, float|int $max): string
    {
        $label = self::number($min);

        return abs($max - $min) >= 0.005 ? $label.'–'.self::number($max) : $label;
    }

    private static function number(float|int $value): string
    {
        return rtrim(rtrim(number_format((float) $value, 2, ',', ''), '0'), ',');
    }

    /** Legacy `formatTemperatureRange()`: "−7…+10 °C"; the true minus (U+2212) and a single ellipsis sign. */
    private static function temperatures(int $min, int $max): string
    {
        $one = fn (int $t) => $t > 0 ? '+'.$t : ($t < 0 ? '−'.abs($t) : '0');

        return $one($min).($min !== $max ? '…'.$one($max) : '').' °C';
    }
}
