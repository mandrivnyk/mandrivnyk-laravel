<?php

namespace App\Modules\Rental\Etl;

use App\Modules\Rental\Models\CatalogueProductRelation;
use Illuminate\Support\Facades\DB;

/**
 * `rental:catalogue:collections:verify` — docs/tasks/P-309-collections-and-related-products.md.
 *
 * Expectations come from the legacy rows, never from what the importer wrote. There is no
 * money in these tables. Cyrillic is compared with `LIKE BINARY`. The "sentinel" checks pin the
 * numbers measured on 2026-10-17 (365 entries without a set, 4 links to an unpublished product,
 * 3 links from a product legacy no longer has, 0 two-way pairs): they go red the day the source
 * changes, which is a reason to look, not a defect of the import.
 *
 * P-324, 2026-10-17: the fresh dump (shop_set_products 397 -> 392) went red on the first sentinel, and
 * the look gave the reason: the five rows that left are exactly the entries of products 201, 293, 294,
 * 295 and 296, all with an empty set_id, and no row was added; so 365 became 360 and nothing else moved.
 */
class CollectionReconciler
{
    public function __construct(private readonly LegacyCollectionSource $legacy) {}

    public function run(): ReconciliationReport
    {
        $report = new ReconciliationReport;
        $sets = $this->legacy->sets()->keyBy(fn ($r) => (string) $r->id);
        $entries = $this->legacy->setProducts();
        $related = $this->legacy->related();
        $legacyProducts = $this->legacy->products()->keyBy(fn ($r) => (int) $r->id);
        $ours = DB::table('catalogue_products')->whereNotNull('legacy_id')->pluck('id', 'legacy_id');
        $published = DB::table('catalogue_products')->whereNotNull('legacy_id')->pluck('is_published', 'legacy_id');

        $this->collections($report, $sets);
        $this->entries($report, $sets, $entries, $ours, $published, $legacyProducts);
        $this->relations($report, $related, $ours, $legacyProducts);

        return $report;
    }

    private function collections(ReconciliationReport $report, $sets): void
    {
        $report->info('-- Добірки --');
        $report->check('catalogue_collections (COUNT)', $sets->count(), DB::table('catalogue_collections')->whereNotNull('legacy_id')->count());
        $report->check('назви добірок, locale=ru (COUNT)', $sets->count(), DB::table('catalogue_collection_translations')->where('locale', 'ru')->count());
        $report->check('назви добірок, locale=uk (джерело українських назв не має)', 0, DB::table('catalogue_collection_translations')->where('locale', 'uk')->count());

        $badSlug = [];
        $badName = [];
        $badSort = [];
        foreach ($sets as $key => $row) {
            $c = DB::table('catalogue_collections')->where('legacy_id', $key)->whereRaw('slug LIKE BINARY ?', [$this->like($key)])->first();
            if ($c === null) {
                $badSlug[] = $key;

                continue;
            }
            if ((int) $c->sort !== (int) $row->sort) {
                $badSort[] = $key;
            }
            $ok = DB::table('catalogue_collection_translations')->where('catalogue_collection_id', $c->id)->where('locale', 'ru')
                ->whereRaw('name LIKE BINARY ?', [$this->like($row->name)])->exists();
            if (! $ok) {
                $badName[] = $key;
            }
        }
        $report->check('slug = legacy id, байт-у-байт (LIKE BINARY)', $sets->count(), $sets->count() - count($badSlug));
        $report->check('назва, байт-у-байт (LIKE BINARY)', $sets->count(), $sets->count() - count($badName));
        $report->check('sort добірки', $sets->count(), $sets->count() - count($badSort));
        $report->check('довжина назв, байтів', $sets->sum(fn ($r) => strlen($r->name)), (int) DB::table('catalogue_collection_translations')->where('locale', 'ru')->sum(DB::raw('LENGTH(name)')));
        foreach (array_merge($badSlug, $badName, $badSort) as $id) {
            $report->info("  розбіжність, legacy_id добірки: {$id}");
        }
        $report->check('типів добірки, відмінних від 0 (статичний список), і добірок з rule (мають бути 0)', 0, $sets->filter(fn ($r) => (int) $r->type !== 0 || $r->rule !== null)->count());
    }

    private function entries(ReconciliationReport $report, $sets, $entries, $ours, $published, $legacyProducts): void
    {
        $report->info('-- Входження в добірки --');
        $withSet = $entries->filter(fn ($r) => (string) $r->set_id !== '');
        $noSet = $entries->count() - $withSet->count();
        $report->check('shop_set_products усього (COUNT) = у добірках + без добірки', $entries->count(), $withSet->count() + $noSet);
        $report->check('рядків з порожнім set_id (не належать жодній добірці, не переносяться) [сторож 2026-10-17, P-324: було 365]', 360, $noSet);
        $unknownSet = $withSet->filter(fn ($r) => ! $sets->has((string) $r->set_id))->count();
        $report->check('рядків зі set_id, якого немає в shop_set (мають бути 0)', 0, $unknownSet);

        $skipped = $withSet->filter(fn ($r) => ! isset($ours[(int) $r->product_id]));
        $report->check('входження, чий товар у нас є (COUNT)', $withSet->count() - $skipped->count(), DB::table('catalogue_collection_products')->whereNotNull('legacy_id')->count());
        $report->info(sprintf('входжень, чий товар у нас відсутній і не перенесений: %d (рішення P-46: не прокатний і не опублікований товар не імпортується)', $skipped->count()));
        $report->check(
            'з них опублікованих у легасі, тобто пропущених без підстави (мають бути 0)',
            0,
            $skipped->filter(fn ($r) => (int) ($legacyProducts[(int) $r->product_id]->status ?? 0) !== 0 || ! isset($legacyProducts[(int) $r->product_id]))->count(),
        );
        foreach ($skipped as $r) {
            $report->info("  немає в нас: {$r->set_id}:{$r->product_id}");
        }

        $report->check('shop_set.count = живих входжень у легасі', $sets->sum(fn ($r) => (int) $r->count), $withSet->count());

        $sortBad = 0;
        foreach ($withSet as $r) {
            $ok = DB::table('catalogue_collection_products as e')
                ->join('catalogue_collections as c', 'c.id', '=', 'e.catalogue_collection_id')
                ->join('catalogue_products as p', 'p.id', '=', 'e.catalogue_product_id')
                ->where('c.legacy_id', (string) $r->set_id)->where('p.legacy_id', (int) $r->product_id)->where('e.sort', (int) $r->sort)->exists();
            if (! $ok && isset($ours[(int) $r->product_id])) {
                $sortBad++;
            }
        }
        $report->check('входження: добірка + товар + sort збігаються поштучно', 0, $sortBad);

        $report->info('-- Склад добірок (замір, не перевірка) --');
        $members = [];
        foreach ($withSet->groupBy(fn ($r) => (string) $r->set_id) as $set => $rows) {
            $ids = $rows->pluck('product_id')->map(fn ($i) => (int) $i)->all();
            $members[$set] = $ids;
            $pub = count(array_filter($ids, fn ($i) => (int) ($legacyProducts[$i]->status ?? 0) === 1));
            $appPub = count(array_filter($ids, fn ($i) => (bool) ($published[$i] ?? false)));
            $report->info(sprintf('добірка %s: товарів %d, опублікованих у легасі %d, опублікованих у нас %d', $set, count($ids), $pub, $appPub));
            $report->check("добірка {$set}: опубліковані (легасі = ми)", $pub, $appPub);
        }
        $keys = array_keys($members);
        if (count($keys) === 2) {
            $report->check('перетин двох добірок (товарів) [сторож 2026-10-17]', 4, count(array_intersect($members[$keys[0]], $members[$keys[1]])));
        }
    }

    private function relations(ReconciliationReport $report, $related, $ours, $legacyProducts): void
    {
        $report->info('-- Звʼязки товарів --');
        $dangling = $related->filter(fn ($r) => ! isset($legacyProducts[(int) $r->product_id]) || ! isset($legacyProducts[(int) $r->related_product_id]));
        $notOurs = $related->filter(fn ($r) => ! isset($ours[(int) $r->product_id]) || ! isset($ours[(int) $r->related_product_id]));

        foreach (CatalogueProductRelation::KINDS as $legacyType => $kind) {
            $all = $related->where('type', $legacyType);
            $expected = $all->filter(fn ($r) => isset($ours[(int) $r->product_id], $ours[(int) $r->related_product_id]))->count();
            $report->check("звʼязків {$legacyType} у легасі", $legacyType === 'cross_selling' ? 62 : 36, $all->count());
            $report->check("звʼязків kind={$kind} (COUNT, без пропущених)", $expected, DB::table('catalogue_product_relations')->whereNotNull('legacy_id')->where('kind', $kind)->count());
        }
        $report->check('звʼязків усього (COUNT)', $related->count() - $notOurs->count(), DB::table('catalogue_product_relations')->whereNotNull('legacy_id')->count());

        $report->check('висячих звʼязків (товара-джерела або цілі немає в самому легасі) [сторож 2026-10-17]', 3, $dangling->count());
        $report->info('  висячі: '.($dangling->isEmpty() ? '-' : $dangling->map(fn ($r) => "{$r->product_id}:{$r->type}:{$r->related_product_id}")->implode(', ')));
        $report->check('звʼязків, пропущених, бо товара немає в нас, окрім висячих (мають бути 0)', 0, $notOurs->count() - $dangling->count());

        $unpublishedLegacy = $related->filter(fn ($r) => isset($legacyProducts[(int) $r->related_product_id]) && (int) $legacyProducts[(int) $r->related_product_id]->status === 0)->count();
        $report->check('звʼязків на неопублікований товар у легасі [сторож 2026-10-17]', 4, $unpublishedLegacy);
        $unpublishedApp = DB::table('catalogue_product_relations as r')->join('catalogue_products as p', 'p.id', '=', 'r.related_product_id')
            ->whereNotNull('r.legacy_id')->where('p.is_published', 0)->count();
        $report->check('звʼязків на неопублікований товар у нас (легасі = ми)', $unpublishedLegacy, $unpublishedApp);

        $keys = [];
        foreach ($related as $r) {
            $keys["{$r->product_id}:{$r->type}:{$r->related_product_id}"] = true;
        }
        $legacyTwoWay = $related->filter(fn ($r) => isset($keys["{$r->related_product_id}:{$r->type}:{$r->product_id}"]))->count();
        $report->check('двосторонніх звʼязків у легасі (однаковий вид, пряма й зворотна) [сторож 2026-10-17]', 0, $legacyTwoWay);
        $appTwoWay = DB::table('catalogue_product_relations as a')->join('catalogue_product_relations as b', function ($j) {
            $j->on('a.catalogue_product_id', '=', 'b.related_product_id')->on('a.related_product_id', '=', 'b.catalogue_product_id')->on('a.kind', '=', 'b.kind');
        })->count();
        $report->check('двосторонніх звʼязків у нас (дзеркала не створено)', $legacyTwoWay, $appTwoWay);
        $report->info(sprintf('односторонніх звʼязків у легасі: %d, двосторонніх: %d', $related->count() - $legacyTwoWay, $legacyTwoWay));

        $wrong = 0;
        foreach ($related as $r) {
            if (! isset($ours[(int) $r->product_id], $ours[(int) $r->related_product_id])) {
                continue;
            }
            $ok = DB::table('catalogue_product_relations')->where('catalogue_product_id', $ours[(int) $r->product_id])
                ->where('related_product_id', $ours[(int) $r->related_product_id])->where('kind', CatalogueProductRelation::KINDS[$r->type])->exists();
            $wrong += $ok ? 0 : 1;
        }
        $report->check('звʼязки: напрямок і вид збігаються поштучно (відсутніх у нас)', 0, $wrong);
    }

    private function like(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $value);
    }
}
