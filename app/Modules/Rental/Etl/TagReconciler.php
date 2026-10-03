<?php

namespace App\Modules\Rental\Etl;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * `rental:catalogue:tags:verify` — docs/tasks/P-92-product-tags-keywords.md.
 *
 * Every expectation is built from the legacy database by the card's rules
 * (in-scope products, tags they carry, uk names from `mylang`), never from
 * what the importer wrote. Text is compared with `LIKE BINARY`: the app
 * collation `utf8mb4_uca1400_ai_ci` ignores case and diacritics, so `=` would
 * call `Ñ` and `N` equal. Lines that are not checks (duplicates, names
 * left out, case differences) are `info`: they are numbers for the owner, not
 * failures, and nothing here nudges the data towards cleaner.
 *
 * Keywords: legacy `shop_product.meta_keywords` is blank on every in-scope
 * product (measured 2026-10-03: 0 of 190; 0 of 489 in the whole prokat
 * database), and the card's "Цвет: зеленый, Состояние: новый…" example is a
 * SKU name, not a keyword. There is therefore no column for them, and the
 * reconciliation goes red if legacy ever has one: that is the point at which
 * somebody must decide where it goes.
 */
class TagReconciler
{
    public function __construct(private readonly LegacyTagSource $legacy) {}

    public function run(): ReconciliationReport
    {
        $report = new ReconciliationReport;

        $tags = $this->legacy->tags();
        $links = $this->legacy->productTags();
        $uk = $this->legacy->tagUkNames();

        $this->measure($report, $tags, $links, $uk);
        $this->checkTags($report, $tags, $uk);
        $this->checkLinks($report, $links);
        $this->checkKeywords($report);

        return $report;
    }

    private function measure(ReconciliationReport $report, Collection $tags, Collection $links, array $uk): void
    {
        $report->info('-- Замір легасі (не перевірки) --');
        $totals = $this->legacy->totals();
        $report->info(sprintf(
            'shop_tag: %d, shop_product_tags: %d; у зоні прокату: тегів %d, звʼязків %d, товарів з тегами %d',
            $totals['tags'],
            $totals['links'],
            $tags->count(),
            $links->count(),
            $links->pluck('product_id')->unique()->count(),
        ));
        $report->info(sprintf(
            'тегів лише на товарах поза зоною (не переносяться): %d; звʼязків поза зоною: %d',
            $totals['tags'] - $tags->count(),
            $totals['links'] - $links->count(),
        ));

        // Duplicates are measured over the in-scope names and, separately,
        // over the whole table, never repaired. Exact = same bytes; "case
        // only" = same after lower-casing but different bytes.
        $names = $tags->pluck('name')->all();
        $exactGroups = collect($names)->countBy()->filter(fn ($n) => $n > 1);
        $caseGroups = collect($names)->groupBy(fn ($n) => mb_strtolower($n))
            ->filter(fn (Collection $g) => $g->unique()->count() > 1);
        $report->info(sprintf(
            'назви тегів, що повторюються байт-у-байт: %d груп (%d рядків); різняться лише регістром: %d груп (%d рядків)',
            $exactGroups->count(),
            $exactGroups->sum(),
            $caseGroups->count(),
            $caseGroups->sum(fn (Collection $g) => $g->count()),
        ));

        $inScopeIds = $tags->pluck('id')->map(fn ($id) => (int) $id)->flip();
        $inScopeUk = array_intersect_key($uk, $inScopeIds->all());
        $orphans = array_diff(array_keys($uk), $tags->pluck('id')->map(fn ($id) => (int) $id)->all());
        $report->info(sprintf(
            'українських назв тегів у mylang: %d; з них на тегах зони: %d; на тегах поза зоною або без тега взагалі: %d (tag id: %s)',
            count($uk),
            count($inScopeUk),
            count($orphans),
            $orphans === [] ? '-' : implode(', ', $orphans),
        ));
    }

    private function checkTags(ReconciliationReport $report, Collection $tags, array $uk): void
    {
        $report->info('-- Теги --');
        $report->check(
            'catalogue_tags (COUNT)',
            $tags->count(),
            DB::table('catalogue_tags')->whereNotNull('legacy_id')->count(),
        );
        $unowned = DB::table('catalogue_tags')->whereNull('legacy_id')->count();
        if ($unowned > 0) {
            $report->info(sprintf('  рядків поза ETL (legacy_id IS NULL), не звіряються: %d', $unowned));
        }

        $ru = [];
        $ukExpected = [];
        foreach ($tags as $row) {
            $ru[(int) $row->id] = $row->name;
            if (isset($uk[(int) $row->id])) {
                $ukExpected[(int) $row->id] = $uk[(int) $row->id];
            }
        }

        foreach (['ru' => $ru, 'uk' => $ukExpected] as $locale => $expected) {
            $report->check(
                "catalogue_tag_translations, locale={$locale} (COUNT)",
                count($expected),
                DB::table('catalogue_tag_translations as t')
                    ->join('catalogue_tags as g', 'g.id', '=', 't.catalogue_tag_id')
                    ->whereNotNull('g.legacy_id')->where('t.locale', $locale)->count(),
            );
            $this->checkText($report, "назва тега, {$locale}", $expected, $locale);
        }

        $report->check(
            'рядків перекладу з порожньою назвою (мають бути 0)',
            0,
            DB::table('catalogue_tag_translations')->whereRaw("TRIM(name) = ''")->count(),
        );
    }

    private function checkLinks(ReconciliationReport $report, Collection $links): void
    {
        $report->info('-- Теги ⇄ товар --');

        $expected = [];
        foreach ($links as $link) {
            $expected[(int) $link->product_id.':'.(int) $link->tag_id] = true;
        }

        $app = [];
        $rows = DB::table('catalogue_product_tag as pt')
            ->join('catalogue_products as p', 'p.id', '=', 'pt.catalogue_product_id')
            ->join('catalogue_tags as g', 'g.id', '=', 'pt.catalogue_tag_id')
            ->whereNotNull('p.legacy_id')->whereNotNull('g.legacy_id')
            ->get(['p.legacy_id as product_legacy_id', 'g.legacy_id as tag_legacy_id']);
        foreach ($rows as $row) {
            $app[$row->product_legacy_id.':'.$row->tag_legacy_id] = true;
        }

        $report->check('catalogue_product_tag (COUNT)', count($expected), count($app));

        $all = array_unique([...array_keys($expected), ...array_keys($app)]);
        $bad = array_values(array_filter($all, fn ($k) => isset($expected[$k]) !== isset($app[$k])));
        $report->check('звʼязки товар:тег: збігаються', count($all), count($all) - count($bad));
        if ($bad !== []) {
            $report->info('  розбіжність (product_legacy_id:tag_legacy_id): '.implode(', ', $bad));
        }

        $expectedProducts = $links->pluck('product_id')->unique()->count();
        $report->check(
            'товарів із тегами (COUNT)',
            $expectedProducts,
            DB::table('catalogue_product_tag as pt')
                ->join('catalogue_products as p', 'p.id', '=', 'pt.catalogue_product_id')
                ->whereNotNull('p.legacy_id')->distinct()->count('pt.catalogue_product_id'),
        );

        // A product without tags stays without them: nothing but the
        // legacy links may create a row.
        $appProducts = DB::table('catalogue_products')->whereNotNull('legacy_id')->count();
        $withoutTags = DB::table('catalogue_products as p')
            ->whereNotNull('p.legacy_id')
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('catalogue_product_tag as pt')->whereColumn('pt.catalogue_product_id', 'p.id'))
            ->count();
        $report->check('товарів без тегів (COUNT)', $appProducts - $expectedProducts, $withoutTags);
    }

    private function checkKeywords(ReconciliationReport $report): void
    {
        $report->info('-- META Keywords товарів --');
        $report->check(
            'товарів зони з непорожніми meta_keywords у легасі (немає куди покласти; має бути 0)',
            0,
            $this->legacy->productKeywords()->count(),
        );
    }

    /**
     * Sum of character lengths, then every value one by one with
     * `LIKE BINARY`.
     *
     * @param  array<int, string>  $expected  legacy tag id => name
     */
    private function checkText(ReconciliationReport $report, string $label, array $expected, string $locale): void
    {
        $legacyLength = 0;
        $mismatches = [];

        foreach ($expected as $legacyId => $value) {
            $legacyLength += mb_strlen($value);

            $matches = $this->row($legacyId, $locale)
                ->whereRaw('t.name LIKE BINARY ?', [$this->escapeLike($value)])
                ->exists();
            if (! $matches) {
                $mismatches[] = $legacyId;
            }
        }

        $appLength = (int) DB::table('catalogue_tag_translations as t')
            ->join('catalogue_tags as g', 'g.id', '=', 't.catalogue_tag_id')
            ->whereNotNull('g.legacy_id')->where('t.locale', $locale)
            ->sum(DB::raw('CHAR_LENGTH(t.name)'));

        $report->check("{$label}: сума довжин", $legacyLength, $appLength);
        $report->check("{$label}: значень збігається", count($expected), count($expected) - count($mismatches));
        if ($mismatches !== []) {
            $report->info('  розбіжність, legacy_id: '.implode(', ', $mismatches));
        }
    }

    private function row(int $legacyId, string $locale): Builder
    {
        return DB::table('catalogue_tag_translations as t')
            ->join('catalogue_tags as g', 'g.id', '=', 't.catalogue_tag_id')
            ->where('g.legacy_id', $legacyId)
            ->where('t.locale', $locale);
    }

    private function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $value);
    }
}
