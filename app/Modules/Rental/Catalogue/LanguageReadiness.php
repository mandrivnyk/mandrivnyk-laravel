<?php

namespace App\Modules\Rental\Catalogue;

use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueCategoryTranslation;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductTranslation;
use App\Modules\Sites\Support\ContentLocale;
use App\Support\LanguageNames;
use App\Support\LocalizedName;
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
    /**
     * The languages a gap is COUNTED in: every language the content is kept in
     * (`config('locales.content')`, P-671). P-675 opened de and en here - the whole point of the
     * screen is to show how much of them is still missing, which is the size of P-678.
     *
     * @return list<string>
     */
    public static function locales(): array
    {
        return array_keys(LanguageNames::content());
    }

    /**
     * The languages a missing name is a FAILURE in, and they are not the same thing.
     *
     * A guard over all four would go red the moment German was declared, on every record at once,
     * and would stay red for months - a guard nobody can get to green is noise. What must not
     * happen is a page the storefront serves IN ITS OWN WORDS with no title.
     *
     * P-676 made that distinction load-bearing rather than theoretical: `/de/` is now served, and
     * for one commit this method read `config('sites.locales')` - so the guard took in German and
     * would have failed on every record in the catalogue. The right set is the languages with
     * pages of their own ({@see ContentLocale::withOwnPages()}): a
     * borrowing language shows the default language's name, so it cannot be nameless.
     *
     * @return list<string>
     */
    public static function guardLocales(): array
    {
        return ContentLocale::withOwnPages();
    }

    public const FIELDS = ['name' => 'Назва', 'summary' => 'Короткий опис', 'description' => 'Опис'];

    /**
     * @return array{products: array<string, mixed>, categories: array<string, mixed>, byCategory: list<array{id: int|null, label: string, total: int, named: array<string, int>}>}
     */
    public static function report(): array
    {
        $products = CatalogueProduct::query()->with('translations')->orderBy('id')->get();
        $categories = CatalogueCategory::query()->with('translations')->orderBy('id')->get();

        return [
            'products' => self::group($products, 'is_published'),
            'categories' => self::group($categories, 'is_active'),
            'byCategory' => self::byCategory($products, $categories),
        ];
    }

    /**
     * P-675: where to START - how many PUBLISHED products of each category have a name in each
     * language, «3 з 14». A total of 1 200 missing names says nothing about which evening's work
     * finishes something; a category that is 11 of 14 does.
     *
     * Categories with no published product are left out: a row of «0 з 0» in every language is a
     * line to scroll past, not a thing to do. Products with no category are gathered under one
     * row with a null id, because they are work too and would otherwise be invisible.
     *
     * @param  Collection<int, CatalogueProduct>  $products
     * @param  Collection<int, CatalogueCategory>  $categories
     * @return list<array{id: int|null, label: string, total: int, named: array<string, int>}>
     */
    private static function byCategory(Collection $products, Collection $categories): array
    {
        $titles = $categories->mapWithKeys(fn (CatalogueCategory $c) => [
            $c->id => LocalizedName::of($c->translations) ?? $c->slug ?? ('#'.$c->id),
        ]);

        $rows = [];

        foreach ($products->where('is_published', true)->groupBy('catalogue_category_id') as $categoryId => $set) {
            $id = $categoryId === '' || $categoryId === null ? null : (int) $categoryId;
            $named = [];

            foreach (self::locales() as $locale) {
                $named[$locale] = $set->reject(fn (CatalogueProduct $p) => self::lacks($p, $locale, 'name'))->count();
            }

            $rows[] = [
                'id' => $id,
                'label' => $id === null ? '— без категорії —' : (string) ($titles[$id] ?? ('#'.$id)),
                'total' => $set->count(),
                'named' => $named,
            ];
        }

        // The ones with most left to do first: that is the order a person reads this in.
        usort($rows, function (array $a, array $b): int {
            $left = fn (array $r) => array_sum(array_map(fn (int $n) => $r['total'] - $n, $r['named']));

            return [$left($b), $a['label']] <=> [$left($a), $b['label']];
        });

        return $rows;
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
            'locales' => array_values(array_filter(self::guardLocales(), fn (string $l) => self::lacks($r, $l, 'name'))),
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
                foreach (self::locales() as $locale) {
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
