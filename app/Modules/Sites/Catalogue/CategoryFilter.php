<?php

namespace App\Modules\Sites\Catalogue;

use App\Modules\Rental\Models\CatalogueCategory;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * P-460: the filter of a category page - which characteristics narrow the list, what a visitor may pick in each, and the products
 * that are left. A port of legacy's `shopFrontendCategoryAction` (the facets, lines 126-210) and `shopProductsCollection::filters()`
 * (the narrowing), without its script: the theme drew sliders with jQuery UI (`filter_lib.js`), which ADR 0033 forbids, and
 * the form below needs none - it is a plain `GET` form, so the server narrows the list and the address says how.
 *
 * **Which characteristics.** The category's own list, `catalogue_category_filter` (P-90): legacy `shop_category.filter`, 8 of
 * our 76 categories carry one (measured 2026-10-25). A category without it has NO filter - production has none there either - and
 * the filter is never built from "whatever is filled": that would be inventing what the owner has not chosen. The legacy token
 * `price` is not carried over (none of the 8 lists it): a rental has fourteen rates and a used price, and "the price" of a product
 * is not one number here.
 *
 * **What a visitor sees in a characteristic** - from the products of the whole category, not of the page and not of what is
 * already picked, as legacy does (its `getFeatureValueIds()` reads the unfiltered collection):
 *  - a boolean is three radio buttons, any / yes / no; the parameter is `code=1` or `code=0`, as in legacy (legacy's boolean "value id" is
 *    that very 0 or 1; ours is the option whose `legacy_id` is 1 or 0);
 *  - a number with a unit (`dimension.*`, `double`) that is not "selectable" is a range, two fields from / to, in the characteristic's
 *    canonical unit (`catalogue_attributes.unit`); the compared number is the option's `value_numeric`, already in that unit;
 *  - anything else is checkboxes of the values the products really have, `code[]=<option id>`; several ticked values of one
 *    characteristic are "or", different characteristics are "and" - legacy's `IN (...)` per feature.
 * A characteristic with fewer than two different values is not shown: it cannot narrow anything. Legacy drops only a range whose
 * ends are equal; the same thought is applied to the rest here (a deviation, named in the P-460 report).
 *
 * **Narrowing.** A product stays if, for EVERY picked characteristic, it has at least one value among the picked ones - a value of
 * the product or of any of its variants (legacy joined the SKU table only for products with selectable features; ours keeps the
 * product-level reading). Nothing here reads stock, bookings or the fleet: it is the catalogue (ADR 0010).
 */
final class CategoryFilter
{
    /** The tolerance of comparing a typed number with a stored double. */
    private const EPSILON = 1e-9;

    /**
     * @param  list<array{id: int, code: string, name: string, kind: string, unit: ?string, values: list<array{key: string, text: string, option: int}>, min: ?float, max: ?float}>  $facets
     * @param  array<string, array{options?: list<int>, min?: ?float, max?: ?float}>  $picked  by characteristic code
     */
    private function __construct(
        private readonly array $facets,
        private readonly array $picked,
    ) {}

    /**
     * @param  Collection<int, int>  $ids  every product of the category, unfiltered
     * @param  array<string, mixed>  $query  the request's query string
     */
    public static function of(CatalogueCategory $category, Collection $ids, string $locale, array $query): self
    {
        $facets = self::build($category, $ids, $locale);
        $picked = [];

        foreach ($facets as $facet) {
            $asked = $query[$facet['code']] ?? null;

            if ($facet['kind'] === 'range') {
                $min = self::number(is_array($asked) ? ($asked['min'] ?? null) : null);
                $max = self::number(is_array($asked) ? ($asked['max'] ?? null) : null);
                if ($min !== null || $max !== null) {
                    $picked[$facet['code']] = ['min' => $min, 'max' => $max];
                }

                continue;
            }

            $known = array_column($facet['values'], 'option', 'key');
            $keys = array_map('strval', array_filter((array) $asked, 'is_scalar'));
            $options = array_values(array_unique(array_filter(array_map(static fn (string $key) => $known[$key] ?? null, $keys))));
            if ($options !== []) {
                $picked[$facet['code']] = ['options' => $options];
            }
        }

        return new self($facets, $picked);
    }

    /** @return bool a characteristic of this category is picked (a parameter that names nothing real does not count) */
    public function active(): bool
    {
        return $this->picked !== [];
    }

    public function exists(): bool
    {
        return $this->facets !== [];
    }

    public function pickedCount(): int
    {
        return count($this->picked);
    }

    /**
     * What the form draws, with what is picked marked.
     *
     * @return list<array{code: string, name: string, kind: string, unit: ?string, values: list<array{key: string, text: string, checked: bool}>, min: ?string, max: ?string, from: string, to: string, open: bool}>
     */
    public function facets(): array
    {
        return array_map(function (array $facet) {
            $pick = $this->picked[$facet['code']] ?? [];
            $values = array_map(static fn (array $value) => [
                'key' => $value['key'],
                'text' => $value['text'],
                'checked' => in_array($value['option'], $pick['options'] ?? [], true),
            ], $facet['values']);

            return [
                'code' => $facet['code'],
                'name' => $facet['name'],
                'kind' => $facet['kind'],
                'unit' => $facet['unit'],
                'values' => $values,
                'min' => $facet['min'] === null ? null : self::text($facet['min']),
                'max' => $facet['max'] === null ? null : self::text($facet['max']),
                'from' => isset($pick['min']) ? self::text($pick['min']) : '',
                'to' => isset($pick['max']) ? self::text($pick['max']) : '',
                'open' => $pick !== [],
            ];
        }, $this->facets);
    }

    /**
     * @param  Collection<int, int>  $ids  the products to narrow, in listing order
     * @return Collection<int, int> those of them that have a picked value in every picked characteristic, same order
     */
    public function narrow(Collection $ids): Collection
    {
        $left = $ids;

        foreach ($this->facets as $facet) {
            $pick = $this->picked[$facet['code']] ?? null;
            if ($pick === null || $left->isEmpty()) {
                continue;
            }

            $rows = DB::table('catalogue_attribute_values as v')
                ->where('v.catalogue_attribute_id', $facet['id'])
                ->whereIn('v.catalogue_product_id', $left->all());

            if ($facet['kind'] === 'range') {
                $rows->join('catalogue_attribute_value_options as o', 'o.id', '=', 'v.catalogue_attribute_value_option_id')
                    ->whereNotNull('o.value_numeric');
                if (($pick['min'] ?? null) !== null) {
                    $rows->where('o.value_numeric', '>=', $pick['min'] - self::EPSILON);
                }
                if (($pick['max'] ?? null) !== null) {
                    $rows->where('o.value_numeric', '<=', $pick['max'] + self::EPSILON);
                }
            } else {
                $rows->whereIn('v.catalogue_attribute_value_option_id', $pick['options']);
            }

            $keep = array_flip($rows->distinct()->pluck('v.catalogue_product_id')->map(static fn ($id) => (int) $id)->all());
            $left = $left->filter(static fn (int $id) => isset($keep[$id]))->values();
        }

        return $left;
    }

    /**
     * @param  Collection<int, int>  $ids
     * @return list<array{id: int, code: string, name: string, kind: string, unit: ?string, values: list<array{key: string, text: string, option: int}>, min: ?float, max: ?float}>
     */
    private static function build(CatalogueCategory $category, Collection $ids, string $locale): array
    {
        $attributes = $category->filters()->with('translations')->get();
        if ($attributes->isEmpty() || $ids->isEmpty()) {
            return [];
        }

        $rows = DB::table('catalogue_attribute_values as v')
            ->join('catalogue_attribute_value_options as o', 'o.id', '=', 'v.catalogue_attribute_value_option_id')
            ->whereIn('v.catalogue_product_id', $ids->all())
            ->whereIn('v.catalogue_attribute_id', $attributes->modelKeys())
            ->select('v.catalogue_attribute_id as attribute_id', 'o.id as option_id', 'o.value', 'o.value_numeric', 'o.legacy_id as option_legacy_id', 'o.sort')
            ->distinct()
            ->get()
            ->groupBy('attribute_id');

        $translated = DB::table('catalogue_attribute_value_option_translations')
            ->whereIn('catalogue_attribute_value_option_id', $rows->flatten(1)->pluck('option_id')->unique()->all())
            ->get(['catalogue_attribute_value_option_id as option_id', 'locale', 'value'])
            ->groupBy('option_id');

        $other = $locale === 'uk' ? 'ru' : 'uk';
        $facets = [];

        foreach ($attributes as $attribute) {
            $mine = $rows->get($attribute->id);
            if ($mine === null || $mine->count() < 2) {
                continue;
            }

            $type = $attribute->value_type instanceof \BackedEnum ? $attribute->value_type->value : (string) $attribute->value_type;
            $name = trim((string) ($attribute->translations->firstWhere('locale', $locale)?->name
                ?? $attribute->translations->firstWhere('locale', $other)?->name ?? $attribute->code));

            $facet = ['id' => $attribute->id, 'code' => $attribute->code, 'name' => $name, 'unit' => $attribute->unit, 'values' => [], 'min' => null, 'max' => null];

            if (! $attribute->is_selectable && ($type === 'double' || str_starts_with($type, 'dimension.')) && $mine->every(static fn ($r) => $r->value_numeric !== null)) {
                $min = (float) $mine->min('value_numeric');
                $max = (float) $mine->max('value_numeric');
                if ($min === $max) {
                    continue;
                }
                $facets[] = ['kind' => 'range', 'min' => $min, 'max' => $max] + $facet;

                continue;
            }

            if ($type === 'boolean') {
                // The parameter is legacy's 0 or 1, the option behind it is the one with that legacy_id.
                $values = $mine->filter(static fn ($r) => $r->option_legacy_id !== null && in_array((int) $r->option_legacy_id, [0, 1], true))
                    ->sortByDesc(static fn ($r) => (int) $r->option_legacy_id)
                    ->map(static fn ($r) => ['key' => (string) (int) $r->option_legacy_id, 'text' => (string) __((int) $r->option_legacy_id === 1 ? 'sites.filter.yes' : 'sites.filter.no', [], $locale), 'option' => (int) $r->option_id])
                    ->values()->all();
                if (count($values) < 2) {
                    continue;
                }
                $facets[] = ['kind' => 'flag', 'values' => $values] + $facet;

                continue;
            }

            $values = $mine->map(function ($r) use ($translated, $locale, $other) {
                $texts = $translated->get($r->option_id, collect());
                $text = $texts->firstWhere('locale', $locale)?->value ?? $texts->firstWhere('locale', $other)?->value ?? $r->value;

                return ['key' => (string) $r->option_id, 'text' => trim((string) $text), 'option' => (int) $r->option_id, 'sort' => (int) $r->sort];
            })->sort(fn (array $a, array $b) => $a['sort'] <=> $b['sort'] ?: strnatcasecmp($a['text'], $b['text']))
                ->map(static fn (array $value) => ['key' => $value['key'], 'text' => $value['text'], 'option' => $value['option']])
                ->values()->all();

            $facets[] = ['kind' => 'choice', 'values' => $values] + $facet;
        }

        return $facets;
    }

    /** A typed number: a decimal comma is a point (legacy `str_replace(',', '.')`); anything else is not a number. */
    private static function number(mixed $value): ?float
    {
        if (! is_scalar($value)) {
            return null;
        }
        $value = str_replace(',', '.', trim((string) $value));

        return $value !== '' && is_numeric($value) ? (float) $value : null;
    }

    private static function text(float $number): string
    {
        $text = rtrim(rtrim(number_format($number, 3, '.', ''), '0'), '.');

        return $text === '' || $text === '-0' ? '0' : $text;
    }
}
