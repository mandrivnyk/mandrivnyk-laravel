<?php

namespace App\Modules\Rental\Etl;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Read-only access to the legacy `prokat` database (E-01:
 * docs/tasks/E-01-rental-catalogue-etl.md). Every method here queries the
 * `legacy_prokat` connection (config/database.php), which is bound to the
 * `legacy_ro` user — read grants only, enforced by the database itself, not
 * just by convention.
 *
 * Table shapes: docs/architecture/rental-schema.md and the ETL report
 * (measured directly against legacy-db, see the E-01 report).
 */
class LegacyCatalogueRepository implements LegacyCatalogueSource
{
    /**
     * The eight rental-branch roots named explicitly by the E-03 card
     * (docs/tasks/E-03-rental-catalogue-scope.md, "Прокатні гілки") — not
     * derived by inspecting which branches currently hold products, because
     * four of them (kayaks, snowboards, power banks, campfire gear) are
     * empty today and would otherwise be mistaken for store branches.
     */
    private const ROOT_LEGACY_CATEGORY_IDS = [63, 64, 65, 53, 66, 67, 68, 12];

    private function connection()
    {
        return DB::connection('legacy_prokat');
    }

    /**
     * Descendants of the eight rental roots (including the roots
     * themselves), out of the 118 rows of `shop_category` — **75 rows**
     * (measured 2026-09-24, docs/tasks/E-03-rental-catalogue-scope.md).
     * `parent_id = 0` is the legacy sentinel for "root" here (not for
     * "inherit", unlike the product-level settings below).
     *
     * A recursive CTE walks `parent_id` down from the roots rather than
     * relying on `shop_category.left_key`/`right_key` (nested set): both
     * give the same 75 rows (cross-checked 2026-09-24), but the recursive
     * walk reads directly as "descendants of these eight ids", matching the
     * card's own words, and does not depend on the nested-set bounds having
     * never drifted from the tree.
     *
     * `url` (P-32, docs/tasks/P-32-category-urls.md) is the address segment
     * — `shop_category.full_url` is not fetched here at all: measured
     * 2026-09-27, it equals the ancestors' `url`s joined with `/` for all 75
     * rows, so the full path is derived from the tree instead of carried as
     * a second column.
     */
    public function categories(): Collection
    {
        $roots = self::ROOT_LEGACY_CATEGORY_IDS;
        $placeholders = implode(',', array_fill(0, count($roots), '?'));

        $rows = $this->connection()->select(<<<SQL
            WITH RECURSIVE rental_tree AS (
                SELECT id FROM shop_category WHERE id IN ({$placeholders})
                UNION ALL
                SELECT c.id
                FROM shop_category c
                INNER JOIN rental_tree t ON c.parent_id = t.id
            )
            SELECT sc.id, sc.parent_id, sc.name, sc.status, sc.url, sc.left_key,
                   sc.description, sc.meta_title, sc.meta_description, sc.sort_price_table
            FROM shop_category sc
            INNER JOIN rental_tree t ON t.id = sc.id
            ORDER BY sc.id
            SQL, $roots);

        return collect($rows);
    }

    /**
     * uk_UA category names, `mylang` (type=category, subtype=name), keyed by
     * `shop_category.id`. Absent key = no Ukrainian translation (ADR 0009).
     *
     * @return array<int, string>
     */
    public function categoryUkNames(): array
    {
        return $this->connection()->table('mylang')
            ->where('locale', 'uk_UA')
            ->where('type', 'category')
            ->where('subtype', 'name')
            ->whereNotNull('text')
            ->where('text', '<>', '')
            ->pluck('text', 'type_id')
            ->mapWithKeys(fn (string $text, string $typeId) => [(int) $typeId => $text])
            ->all();
    }

    /**
     * uk_UA category texts (P-112), `mylang` (type=category), keyed by
     * subtype then `shop_category.id`. Subtypes: description, meta_title,
     * meta_description. Blank values are left out. Like `categoryUkNames()`
     * it covers all 118 legacy categories; callers filter to their scope.
     * There is no `summary` subtype in legacy for categories.
     *
     * @return array<string, array<int, string>>
     */
    public function categoryUkTexts(): array
    {
        $subtypes = ['description', 'meta_title', 'meta_description'];

        $rows = $this->connection()->table('mylang')
            ->where('locale', 'uk_UA')
            ->where('type', 'category')
            ->whereIn('subtype', $subtypes)
            ->whereNotNull('text')
            ->whereRaw("TRIM(text) <> ''")
            ->select(['subtype', 'type_id', 'text'])
            ->get();

        $byType = array_fill_keys($subtypes, []);
        foreach ($rows as $row) {
            $byType[$row->subtype][(int) $row->type_id] = $row->text;
        }

        return $byType;
    }

    /**
     * The `shop_prokat` rows joined to their `shop_product` row — the
     * rental catalogue's scope, per docs/tasks/E-01, "Що саме брати", minus
     * the products that are neither rented nor published (P-46,
     * `LegacyRentalScope`): 190 of the 201 (measured 2026-10-01).
     * `category_id` can be legacy-null (3 rows, measured 2026-09-23).
     */
    public function products(): Collection
    {
        return $this->connection()->table('shop_prokat as sk')
            ->join('shop_product as sp', 'sp.id', '=', 'sk.product_id')
            // P-34, docs/tasks/P-34-main-variant.md: `sp.sku_id` names the
            // main variant, but 4 of the 200 filled values (measured
            // 2026-09-28) point at a `shop_product_skus` row that was since
            // deleted — this LEFT JOIN is what tells a real reference apart
            // from a dangling one, without trusting whatever
            // `VariantImporter` did or did not manage to create.
            ->leftJoin('shop_product_skus as main_sku', 'main_sku.id', '=', 'sp.sku_id')
            ->select([
                'sk.id as prokat_id',
                'sk.product_id',
                'sk.enabled',
                'sk.prokat_name',
                'sk.prokat_description',
                'sk.prokat_extra_info',
                'sk.deposit_price',
                'sk.minimum_rental_days_override',
                'sk.weekend_mode',
                'sk.maximum_quantity',
                'sk.buffer_days',
                'sk.price_1', 'sk.price_2', 'sk.price_3', 'sk.price_4', 'sk.price_5',
                'sk.price_6', 'sk.price_7', 'sk.price_8', 'sk.price_9', 'sk.price_10',
                'sk.price_11', 'sk.price_12', 'sk.price_13', 'sk.price_14',
                'sk.price_next',
                'sp.category_id',
                'sp.url',
                'sp.name as product_name',
                'sp.description as product_description',
                'sp.summary as product_summary',
                'sp.status as product_status',
                'sp.price as product_price',
                'sp.video_url',
                // P-96: hand-written SEO of the product, ru side.
                'sp.meta_title',
                'sp.meta_description',
                'sp.sku_id',
                DB::raw('(main_sku.id IS NOT NULL) as main_sku_exists'),
            ])
            ->tap(fn ($q) => LegacyRentalScope::apply($q, 'sk', 'sp'))
            ->orderBy('sk.product_id')
            ->get();
    }

    /**
     * uk_UA product-level text, `mylang` (type=product), keyed by subtype
     * then `shop_product.id`. Only the six subtypes docs/tasks/E-01 lists
     * in "Що саме брати" are fetched — `mylang` carries plenty of unrelated
     * rows (SKU names, features, tags) that are out of this ETL's scope.
     *
     * @return array<string, array<int, string>>
     */
    public function productUkTexts(): array
    {
        $subtypes = ['name', 'prokat_name', 'description', 'prokat_description', 'summary', 'prokat_extra_info', 'meta_title', 'meta_description'];

        $rows = $this->connection()->table('mylang')
            ->where('locale', 'uk_UA')
            ->where('type', 'product')
            ->whereIn('subtype', $subtypes)
            ->whereNotNull('text')
            ->where('text', '<>', '')
            ->select(['subtype', 'type_id', 'text'])
            ->get();

        $byType = array_fill_keys($subtypes, []);
        foreach ($rows as $row) {
            $byType[$row->subtype][(int) $row->type_id] = $row->text;
        }

        return $byType;
    }

    /**
     * SKU codes of the rental products. Shop-Script keeps the article on the
     * SKU, not the product: of 201 rental products 21 have exactly one SKU,
     * 175 several and 5 none (measured 2026-09-23).
     *
     * @return array<int, list<string>>
     */
    public function productSkuCodes(): array
    {
        $rows = $this->connection()->table('shop_product_skus as s')
            ->join('shop_prokat as sk', 'sk.product_id', '=', 's.product_id')
            ->tap(fn ($q) => LegacyRentalScope::apply($q))
            ->select(['s.product_id', 's.sku'])
            ->orderBy('s.id')
            ->get();

        $codes = [];
        foreach ($rows as $row) {
            $codes[(int) $row->product_id][] = (string) $row->sku;
        }

        return $codes;
    }

    /**
     * SKU rows for the "used" (б/у) price rule (E-02:
     * docs/tasks/E-02-rental-prices-etl.md) — same join as
     * `productSkuCodes()`, but carrying `name`/`price`/`available` too,
     * since `usedPriceFromSkus()` needs the SKU label and price, not just
     * the code.
     *
     * @return array<int, list<object>>
     */
    public function productUsedPriceSkus(): array
    {
        $rows = $this->connection()->table('shop_product_skus as s')
            ->join('shop_prokat as sk', 'sk.product_id', '=', 's.product_id')
            ->tap(fn ($q) => LegacyRentalScope::apply($q))
            ->select(['s.product_id', 's.name', 's.sku', 's.price', 's.available'])
            ->orderBy('s.id')
            ->get();

        $skus = [];
        foreach ($rows as $row) {
            $skus[(int) $row->product_id][] = $row;
        }

        return $skus;
    }

    /**
     * Total row count of `shop_product` (489, measured 2026-09-23) — the
     * store's full catalogue, used only to size up the 2018-clone overlap
     * (docs/migration/02-catalog-overlap.md), never imported by this ETL.
     */
    public function storeProductTotal(): int
    {
        return (int) $this->connection()->table('shop_product')->count();
    }

    /**
     * `shop_product` rows with no matching `shop_prokat` configuration —
     * the 2018-clone remnants docs/tasks/E-01 asks to count, not import.
     */
    public function storeOnlyProducts(): Collection
    {
        return $this->connection()->table('shop_product as sp')
            ->leftJoin('shop_prokat as sk', 'sk.product_id', '=', 'sp.id')
            ->whereNull('sk.id')
            ->select(['sp.id', 'sp.status'])
            ->get();
    }

    /**
     * `shop_category_products` for the rental products, unfiltered — **302
     * rows** (measured 2026-09-24, E-03). Filtering out the 9 that point
     * into store categories is the caller's job (`categories()`'s scope
     * decides what survives).
     */
    public function productCategoryLinks(): Collection
    {
        return $this->connection()->table('shop_category_products as cp')
            ->join('shop_prokat as sk', 'sk.product_id', '=', 'cp.product_id')
            ->tap(fn ($q) => LegacyRentalScope::apply($q))
            ->select(['cp.product_id', 'cp.category_id', 'cp.sort'])
            ->orderBy('cp.product_id')
            ->orderBy('cp.sort')
            ->orderBy('cp.category_id')
            ->get();
    }
}
