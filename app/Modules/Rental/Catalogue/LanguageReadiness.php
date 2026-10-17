<?php

namespace App\Modules\Rental\Catalogue;

use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueCategoryTranslation;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductTranslation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * P-302: how many catalogue records lack a name, a summary or a description in each
 * of the two languages (ADR 0009). Read-only: it counts, it never writes a text.
 *
 * "Lacks" is one thing, whichever way it happens: no translation row, a NULL field,
 * or a field that is empty after trim(). The storefront prints an empty string in all
 * three cases.
 *
 * Only `name`, `summary` and `description` are counted. `seo_title` and `seo_description`
 * are deliberately NOT a gap: the legacy shop builds them from `titlemask` masks and never
 * stores them on the product, so they are empty on 148 of 151 published products by design
 * (R-08, point 18). Filling them is another card (the masks). Do not add them here to
 * "fix" the count.
 *
 * Only a missing NAME is a guard failure (LanguageReadinessGuardTest): a title-less page
 * is broken, whereas a missing summary or description is the normal state of dozens.
 */
final class LanguageReadiness
{
    public const LOCALES = ['uk', 'ru'];

    public const FIELDS = ['name' => 'Назва', 'summary' => 'Короткий опис', 'description' => 'Опис'];

    /**
     * @return array{products: array<string, mixed>, categories: array<string, mixed>}
     */
    public static function report(): array
    {
        $products = CatalogueProduct::query()->with('translations')->orderBy('id')->get();
        $categories = CatalogueCategory::query()->with('translations')->orderBy('id')->get();

        return [
            'products' => self::group($products, 'is_published'),
            'categories' => self::group($categories, 'is_active'),
        ];
    }

    /**
     * Records without a name in some language, named: for the guard and the screen.
     *
     * @return Collection<int, array{id: int, legacy_id: int|null, slug: string, active: bool, locales: list<string>}>
     */
    public static function nameless(Collection $records, string $activeColumn): Collection
    {
        return $records->map(fn (Model $r) => [
            'id' => $r->id,
            'legacy_id' => $r->legacy_id,
            'slug' => (string) $r->slug,
            'active' => (bool) $r->{$activeColumn},
            'locales' => array_values(array_filter(self::LOCALES, fn (string $l) => self::lacks($r, $l, 'name'))),
        ])->filter(fn (array $row) => $row['locales'] !== [])->values();
    }

    /**
     * The guard's input: ACTIVE products and categories lacking a name in some language.
     *
     * @return Collection<int, array{kind: string, label: string, slug: string, locales: list<string>}>
     */
    public static function namelessActive(): Collection
    {
        $rows = collect();
        $sets = [
            'product' => [CatalogueProduct::query()->with('translations')->where('is_published', true)->orderBy('id')->get(), 'is_published'],
            'category' => [CatalogueCategory::query()->with('translations')->where('is_active', true)->orderBy('id')->get(), 'is_active'],
        ];
        foreach ($sets as $kind => [$records, $column]) {
            foreach (self::nameless($records, $column) as $r) {
                $rows->push(['kind' => $kind, 'label' => (string) ($r['legacy_id'] ?? '#'.$r['id']), 'slug' => $r['slug'], 'locales' => $r['locales']]);
            }
        }

        return $rows;
    }

    public static function lacks(Model $record, string $locale, string $field): bool
    {
        /** @var CatalogueProductTranslation|CatalogueCategoryTranslation|null $row */
        $row = $record->translations->firstWhere('locale', $locale);
        $value = $row?->{$field};

        return $value === null || trim((string) $value) === '';
    }

    /** @return array<string, mixed> */
    private static function group(Collection $records, string $activeColumn): array
    {
        $out = [];
        foreach (['active' => true, 'inactive' => false] as $key => $isActive) {
            $set = $records->filter(fn (Model $r) => (bool) $r->{$activeColumn} === $isActive);
            $counts = [];
            foreach (self::FIELDS as $field => $label) {
                foreach (self::LOCALES as $locale) {
                    $counts[$field][$locale] = $set->filter(fn (Model $r) => self::lacks($r, $locale, $field))->count();
                }
            }
            $out[$key] = [
                'total' => $set->count(),
                'counts' => $counts,
                'nameless' => self::nameless($set, $activeColumn),
            ];
        }

        return $out;
    }
}
