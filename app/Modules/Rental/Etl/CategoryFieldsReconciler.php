<?php

namespace App\Modules\Rental\Etl;

use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * `rental:catalogue:category-fields:verify` — P-90,
 * docs/tasks/P-90-category-fields.md.
 *
 * Every expectation is derived from legacy by the card's rules, not from what
 * the importer did. Besides the fields that are carried, it re-measures the
 * numbers the card stands on to leave five fields behind (sort of products,
 * visibility by storefront, social tags, dynamic categories, and the kind of a
 * category picture): if any of them changes in legacy, the check goes red and
 * the decision has to be looked at again rather than walked around.
 *
 * There are no money fields in this part of the data; the sums here are the
 * summed lengths of the texts.
 */
class CategoryFieldsReconciler
{
    /** Measured 2026-10-04; see P-90. */
    private const EXPECTED_SENTINELS = [
        'sort_products_filled' => 0,
        'routes_rows' => 1,
        'og_rows' => 0,
        'dynamic_categories' => 0,
        'image_kinds_other' => 0,
    ];

    public function __construct(private readonly LegacyCategoryFieldsSource $legacy) {}

    public function run(): ReconciliationReport
    {
        $report = new ReconciliationReport;
        $rows = $this->legacy->categories();
        $ukKeywords = array_intersect_key($this->legacy->ukKeywords(), $rows->pluck('id', 'id')->all());

        $owned = DB::table('catalogue_categories')->whereNotNull('legacy_id');

        $report->info('-- Поля категорії (P-90) --');
        $report->info('Грошових полів у цій звірці немає; суми нижче — довжини текстів.');
        $report->info(sprintf(
            'Категорій у легасі %d, у scope прокату %d, поза scope %d (не переносяться, E-03).',
            $this->legacy->totalCategories(), $rows->count(), $this->legacy->totalCategories() - $rows->count(),
        ));

        // Switches.
        $expectedIncludes = $rows->mapWithKeys(fn ($r) => [(int) $r->id => (int) $r->include_sub_categories === 1]);
        $report->check('товари з підкатегорій (COUNT)', $expectedIncludes->filter()->count(), (clone $owned)->where('includes_subcategory_products', true)->count());
        $this->checkFlags($report, 'товари з підкатегорій: збігається по категоріях', $expectedIncludes->all(), 'includes_subcategory_products');

        $expectedHome = $rows->mapWithKeys(fn ($r) => [(int) $r->id => CategoryFieldsImporter::homepage($r->show_on_homepage_param)]);
        $report->check('на головній (COUNT)', $expectedHome->filter()->count(), (clone $owned)->where('show_on_homepage', true)->count());
        $this->checkFlags($report, 'на головній: збігається по категоріях', $expectedHome->all(), 'show_on_homepage');

        $mainPage = $rows->filter(fn ($r) => (int) $r->show_main_page !== 0);
        $report->info(sprintf(
            '  show_main_page у scope: %d категорій, не переноситься; перетин з параметром show_on_homepage: %d.',
            $mainPage->count(), $mainPage->filter(fn ($r) => $expectedHome[(int) $r->id])->count(),
        ));

        // Keywords.
        $ru = $rows->mapWithKeys(fn ($r) => [(int) $r->id => $this->filled($r->meta_keywords) ? $r->meta_keywords : null])->all();
        $uk = $rows->mapWithKeys(fn ($r) => [(int) $r->id => $ukKeywords[(int) $r->id] ?? null])->all();
        foreach (['ru' => $ru, 'uk' => $uk] as $locale => $expected) {
            $report->check(
                "ключові слова категорії, locale={$locale} (COUNT)",
                count(array_filter($expected, fn ($v) => $v !== null)),
                DB::table('catalogue_category_translations')->where('locale', $locale)->whereNotNull('seo_keywords')->count(),
            );
            $report->check(
                "порожніх рядків ключових слів, locale={$locale} (мають бути 0)",
                0,
                DB::table('catalogue_category_translations')->where('locale', $locale)->where('seo_keywords', '')->count(),
            );
            $this->checkText($report, "ключові слова, {$locale}", $expected, fn (int $legacyId) => DB::table('catalogue_category_translations as t')
                ->join('catalogue_categories as c', 'c.id', '=', 't.catalogue_category_id')
                ->where('c.legacy_id', $legacyId)->where('t.locale', $locale), 't.seo_keywords', $locale);
        }

        // Filters.
        $expectedFilters = [];
        $unresolvable = 0;
        $attributeLegacyIds = DB::table('catalogue_attributes')->whereNotNull('legacy_id')->pluck('legacy_id')->map(fn ($v) => (int) $v)->flip();
        foreach ($rows as $r) {
            $list = [];
            foreach (CategoryFieldsImporter::filterTokens($r->filter) as $token) {
                if (ctype_digit($token) && $attributeLegacyIds->has((int) $token)) {
                    $list[] = (int) $token;
                } else {
                    $unresolvable++;
                    $report->info("  фільтр без характеристики: категорія {$r->id}, елемент «{$token}»");
                }
            }
            $expectedFilters[(int) $r->id] = $list;
        }
        $report->check('категорій із переліком фільтрів (COUNT)', count(array_filter($expectedFilters)), DB::table('catalogue_category_filter')->distinct()->count('catalogue_category_id'));
        $report->check('посилань категорія-фільтр (COUNT)', array_sum(array_map('count', $expectedFilters)), DB::table('catalogue_category_filter')->count());
        $report->check('елементів фільтра без характеристики (мають бути 0)', 0, $unresolvable);

        $actual = DB::table('catalogue_category_filter as f')
            ->join('catalogue_categories as c', 'c.id', '=', 'f.catalogue_category_id')
            ->join('catalogue_attributes as a', 'a.id', '=', 'f.catalogue_attribute_id')
            ->orderBy('c.legacy_id')->orderBy('f.sort')
            ->get(['c.legacy_id as category_legacy_id', 'a.legacy_id as attribute_legacy_id', 'f.sort as position'])
            ->groupBy('category_legacy_id')
            ->map(fn ($g) => $g->pluck('attribute_legacy_id')->map(fn ($v) => (int) $v)->all());

        $mismatched = [];
        foreach ($expectedFilters as $legacyId => $list) {
            // P-460: the order we expect is the legacy's with the owner's named swaps applied (KnownFilterOrder).
            // Nothing is hidden: the swaps are listed below with the day they were measured.
            if (($actual[$legacyId] ?? []) !== KnownFilterOrder::applied((int) $legacyId, $list)) {
                $mismatched[] = $legacyId;
            }
        }
        $report->check('порядок фільтрів: збігається по категоріях (з відомими перестановками)', count($expectedFilters), count($expectedFilters) - count($mismatched));
        foreach (KnownFilterOrder::swaps() as $categoryLegacyId => $pairs) {
            foreach ($pairs as [$one, $other]) {
                $report->info(sprintf('  свідома перестановка (власник, зміряно %s): категорія %d, характеристики %d <-> %d', KnownFilterOrder::MEASURED, $categoryLegacyId, $one, $other));
            }
        }
        if ($mismatched !== []) {
            $report->info('  розбіжність, legacy_id: '.implode(', ', $mismatched));
        }
        $longest = collect($expectedFilters)->sortByDesc(fn ($l) => count($l))->keys()->first();
        if ($longest !== null) {
            $report->info(sprintf('  найдовший перелік: категорія %d, %d елементів: %s', $longest, count($expectedFilters[$longest]), implode(',', $expectedFilters[$longest])));
        }

        // Re-measured premises of what is deliberately left behind.
        $report->info('-- Чого не переносимо: числа, на яких тримається рішення --');
        $sentinels = $this->legacy->sentinels();
        foreach (self::EXPECTED_SENTINELS as $key => $expected) {
            $report->check("легасі: {$key} (виміряно 2026-10-04)", $expected, $sentinels[$key] ?? 'немає');
        }

        return $report;
    }

    /**
     * @param  array<int, bool>  $expected  legacy id => flag
     */
    private function checkFlags(ReconciliationReport $report, string $label, array $expected, string $column): void
    {
        $actual = DB::table('catalogue_categories')->whereNotNull('legacy_id')->pluck($column, 'legacy_id');
        $mismatches = [];
        foreach ($expected as $legacyId => $flag) {
            if (! $actual->has($legacyId) || (bool) $actual[$legacyId] !== $flag) {
                $mismatches[] = $legacyId;
            }
        }

        $report->check($label, count($expected), count($expected) - count($mismatches));
        if ($mismatches !== []) {
            $report->info('  розбіжність, legacy_id: '.implode(', ', $mismatches));
        }
    }

    /**
     * @param  array<int, ?string>  $expected  legacy id => value; null means the column must be NULL
     * @param  Closure(int): Builder  $row
     */
    private function checkText(ReconciliationReport $report, string $label, array $expected, Closure $row, string $column, string $locale): void
    {
        $legacyLength = 0;
        $mismatches = [];

        foreach ($expected as $legacyId => $value) {
            $legacyLength += $value === null ? 0 : mb_strlen($value);

            $query = $row($legacyId);
            $matches = $value === null
                ? ($query->whereNull($column)->exists() || ! (clone $row($legacyId))->exists())
                : $query->whereRaw("{$column} LIKE BINARY ?", [$this->escapeLike($value)])->exists();

            if (! $matches) {
                $mismatches[] = $legacyId;
            }
        }

        $appLength = (int) DB::table('catalogue_category_translations')->where('locale', $locale)->sum(DB::raw('CHAR_LENGTH(seo_keywords)'));

        $report->check("{$label}: сума довжин", $legacyLength, $appLength);
        $report->check("{$label}: значень збігається (LIKE BINARY)", count($expected), count($expected) - count($mismatches));
        if ($mismatches !== []) {
            $report->info('  розбіжність, legacy_id: '.implode(', ', $mismatches));
        }
    }

    private function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $value);
    }

    private function filled(?string $value): bool
    {
        return $value !== null && trim($value) !== '';
    }
}
