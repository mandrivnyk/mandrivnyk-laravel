<?php

namespace App\Modules\Rental\Etl;

use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * `rental:catalogue:verify` — docs/tasks/E-01-rental-catalogue-etl.md,
 * "Звірка — обовʼязкова частина задачі", extended for categories/pivot in
 * E-03, docs/tasks/E-03-rental-catalogue-scope.md.
 *
 * Every expectation is derived from the legacy database by the card's
 * transformation rules, never from what the importer did or decided: no
 * legacy row is excused from the comparison. Anything the import failed to
 * carry over in full — a missing row, a truncated or altered text, a lost
 * sum — is a mismatch and fails the command. `checkCategoryLinks()` in
 * particular rebuilds the expected pivot set from scratch (legacy links
 * filtered to the 75 rental branches, plus the one forced-canonical case)
 * rather than asking the importer what it did.
 *
 * P-15, docs/tasks/P-15-derived-prices.md: `article`, `price` and
 * `used_price` are gone from this reconciler along with the columns —
 * `CatalogueImporter` no longer writes them, so there is nothing here to
 * compare against legacy. `VariantReconciler` (`rental:catalogue:variants:verify`)
 * owns the equivalent checks on `catalogue_product_variants` instead.
 */
class CatalogueReconciler
{
    private const PRODUCT_TEXT_FIELDS = ['name', 'item_name', 'summary', 'description', 'extra_info', 'seo_title', 'seo_description'];

    public function __construct(private readonly LegacyCatalogueSource $legacy) {}

    public function run(): ReconciliationReport
    {
        $report = new ReconciliationReport;

        $categories = $this->legacy->categories();
        $ukCategoryNames = $this->legacy->categoryUkNames();
        $ukCategoryTexts = $this->legacy->categoryUkTexts();
        $products = $this->legacy->products();
        $ukTexts = $this->legacy->productUkTexts();
        $categoryLinks = $this->legacy->productCategoryLinks();

        $this->checkCategories($report, $categories, $ukCategoryNames, $ukCategoryTexts);
        $this->checkProducts($report, $products, $categories);
        $this->checkMainVariant($report, $products);
        $this->checkCategoryLinks($report, $categories, $products, $categoryLinks);
        $this->checkProductTranslations($report, $products, $ukTexts);
        $this->checkTariffs($report, $products);
        $this->reportSideNotes($report, $products, $ukTexts);

        return $report;
    }

    /**
     * @param  array<string, array<int, string>>  $ukTexts
     */
    private function checkCategories(ReconciliationReport $report, Collection $categories, array $ukNames, array $ukTexts): void
    {
        $report->info('-- Категорії --');
        // Only rows this ETL owns (legacy_id IS NOT NULL) are compared. A
        // category someone created by hand is not a discrepancy and must not
        // read as one: on E-03 an unscoped count turned one hand-made row
        // into a failing check, and the row was deleted to make the number
        // fit. The ETL neither writes nor deletes such rows — it reports them.
        $report->check(
            'catalogue_categories (COUNT)',
            $categories->count(),
            DB::table('catalogue_categories')->whereNotNull('legacy_id')->count(),
        );
        $this->reportUnowned($report, 'catalogue_categories');

        // E-03, docs/tasks/E-03-rental-catalogue-scope.md: the 43 store
        // branches must not just be *absent by count* (75 could hide a
        // swapped-in row by accident) — this proves none of them, by
        // legacy_id, is still present.
        $keepLegacyIds = $categories->pluck('id')->map(fn ($id) => (int) $id)->all();
        $leftoverStoreCategories = DB::table('catalogue_categories')
            ->whereNotNull('legacy_id')
            ->whereNotIn('legacy_id', $keepLegacyIds)
            ->count();
        $report->check('магазинні категорії, що лишились (мають бути 0)', 0, $leftoverStoreCategories);

        $expectedParents = [];
        foreach ($categories as $row) {
            $expectedParents[(int) $row->id] = (int) $row->parent_id !== 0 ? (int) $row->parent_id : null;
        }
        $appParents = DB::table('catalogue_categories as c')
            ->leftJoin('catalogue_categories as p', 'p.id', '=', 'c.parent_id')
            ->get(['c.legacy_id as legacy_id', 'p.legacy_id as related_legacy_id'])
            ->pluck('related_legacy_id', 'legacy_id')
            ->all();
        $this->checkPairs($report, 'дерево: батьківська категорія', $expectedParents, $appParents);

        $expectedActive = $categories->filter(fn ($row) => (bool) $row->status)->count();
        $report->check('активних категорій', $expectedActive, DB::table('catalogue_categories')->whereNotNull('legacy_id')->where('is_active', true)->count());

        // P-32, docs/tasks/P-32-category-urls.md: `slug` from
        // `shop_category.url`, unchanged — every one of the 75 rental
        // categories must have it filled, none left empty.
        $urls = [];
        foreach ($categories as $row) {
            $urls[(int) $row->id] = $row->url;
        }
        $report->check(
            'catalogue_categories.slug заповнено (COUNT)',
            $categories->count(),
            DB::table('catalogue_categories')->whereNotNull('legacy_id')->whereNotNull('slug')->count(),
        );
        $this->checkText(
            $report,
            'slug категорії',
            $urls,
            fn (int $legacyId) => DB::table('catalogue_categories')->where('legacy_id', $legacyId),
            'slug',
            DB::table('catalogue_categories')->whereNotNull('legacy_id'),
        );

        // P-407: `sort_price_table` -> `price_table_order`, per category, both directions (a NULL on either
        // side is a value too). Integers, so a plain comparison, not the binary text check.
        $expectedOrder = [];
        foreach ($categories as $row) {
            $expectedOrder[(int) $row->id] = isset($row->sort_price_table) ? (int) $row->sort_price_table : null;
        }
        $appOrder = DB::table('catalogue_categories')->whereNotNull('legacy_id')->pluck('price_table_order', 'legacy_id')
            ->map(fn ($v) => $v === null ? null : (int) $v)->all();
        $orderMismatches = [];
        foreach ($expectedOrder as $legacyId => $order) {
            if (! array_key_exists($legacyId, $appOrder) || $appOrder[$legacyId] !== $order) {
                $orderMismatches[] = $legacyId;
            }
        }
        sort($orderMismatches);
        $report->check('порядок блоків таблиці цін (sort_price_table): збігається', count($expectedOrder), count($expectedOrder) - count($orderMismatches));
        foreach ($orderMismatches as $legacyId) {
            $report->fail("sort_price_table розходиться, legacy category {$legacyId}");
        }

        $ru = [];
        foreach ($categories as $row) {
            $ru[(int) $row->id] = $row->name;
        }

        // `categoryUkNames()` reads `mylang` for every legacy category, the
        // 43 store branches included — LegacyCatalogueRepository doc­blocks
        // it that way on purpose, so the filtering to "what should actually
        // be imported" stays a transformation rule here, not baked into the
        // legacy read (same reasoning as `productCategoryLinks()`, E-03).
        $ukNamesInScope = array_intersect_key($ukNames, $ru);

        foreach (['ru' => $ru, 'uk' => $ukNamesInScope] as $locale => $names) {
            $report->check(
                "catalogue_category_translations, locale={$locale} (COUNT)",
                count($names),
                $this->ownedCategoryTranslations($locale)->count(),
            );
            $this->checkText(
                $report,
                "назва категорії, {$locale}",
                $names,
                fn (int $legacyId) => DB::table('catalogue_category_translations as t')
                    ->join('catalogue_categories as c', 'c.id', '=', 't.catalogue_category_id')
                    ->where('c.legacy_id', $legacyId)
                    ->where('t.locale', $locale),
                't.name',
                $this->ownedCategoryTranslations($locale),
            );
        }

        $this->checkCategoryTexts($report, $categories, $ukNamesInScope, $ukTexts);
    }

    /**
     * P-112: description / seo_title / seo_description of the category, per
     * language. The expectation is derived from legacy only: ru from the
     * `shop_category` columns, uk from `mylang`, narrowed to the categories
     * in scope and — for uk — to those that have a uk name (no name, no uk
     * row; the rest is reported, not carried). `summary` has no legacy source
     * and must stay NULL everywhere.
     *
     * @param  Collection<int, object>  $categories
     * @param  array<int, string>  $ukNamesInScope
     * @param  array<string, array<int, string>>  $ukTexts
     */
    private function checkCategoryTexts(ReconciliationReport $report, Collection $categories, array $ukNamesInScope, array $ukTexts): void
    {
        $columns = ['description' => 'description', 'meta_title' => 'seo_title', 'meta_description' => 'seo_description'];
        $expected = ['ru' => [], 'uk' => []];

        foreach ($columns as $legacyField => $column) {
            foreach ($categories as $row) {
                $id = (int) $row->id;
                $value = $row->{$legacyField};
                $expected['ru'][$column][$id] = $this->filled($value) ? $value : null;
                if (array_key_exists($id, $ukNamesInScope)) {
                    $expected['uk'][$column][$id] = $ukTexts[$legacyField][$id] ?? null;
                }
            }

            $inScope = $categories->pluck('id')->map(fn ($id) => (int) $id)->flip();
            $all = $ukTexts[$legacyField] ?? [];
            $report->info(sprintf(
                'uk %s категорій: у легасі %d, поза зоною імпорту %d, без українського імені (не перенесено) %d',
                $legacyField,
                count($all),
                count(array_diff_key($all, $inScope->all())),
                count(array_diff_key(array_intersect_key($all, $inScope->all()), $ukNamesInScope)),
            ));
        }

        foreach ($expected as $locale => $byColumn) {
            foreach ($byColumn as $column => $values) {
                $report->check(
                    "категорія, {$column}, {$locale}: має приїхати (COUNT)",
                    count(array_filter($values, fn ($v) => $v !== null)),
                    $this->ownedCategoryTranslations($locale)->whereNotNull("t.{$column}")->count(),
                );
                // P-130: deliberately NOT narrowed. "No '' in a text column" is a rule of the table, not a
                // comparison with legacy: the category screen stores a blank field as NULL (proven in
                // OwnCategoryReconciliationTest, a name-only own category), so a '' from our own row would
                // be a real fault to catch, not a legacy mismatch.
                $report->check(
                    "категорія, {$column}, {$locale}: порожніх рядків (мають бути 0)",
                    0,
                    DB::table('catalogue_category_translations')->where('locale', $locale)->where($column, '')->count(),
                );
                $this->checkText(
                    $report,
                    "категорія, {$column}, {$locale}",
                    $values,
                    fn (int $legacyId) => DB::table('catalogue_category_translations as t')
                        ->join('catalogue_categories as c', 'c.id', '=', 't.catalogue_category_id')
                        ->where('c.legacy_id', $legacyId)
                        ->where('t.locale', $locale),
                    "t.{$column}",
                    $this->ownedCategoryTranslations($locale),
                );
            }
        }

        // P-130: ETL-owned categories only. `summary` has no legacy source, so the ETL must never fill it,
        // but the category screen has a summary field: a hand-made category's summary is ours, not a fault.
        $report->check('категорія, summary заповнено (немає джерела; має бути 0)', 0, $this->ownedCategoryTranslations()->whereNotNull('t.summary')->count());
    }

    /**
     * @param  Collection<int, object>  $categories  the 75 rental branches — canonical must be among them (E-03)
     */
    private function checkProducts(ReconciliationReport $report, Collection $products, Collection $categories): void
    {
        $report->info('-- Товари --');
        $report->check(
            'catalogue_products (COUNT)',
            $products->count(),
            DB::table('catalogue_products')->whereNotNull('legacy_id')->count(),
        );
        $this->reportUnowned($report, 'catalogue_products');

        $validCategoryLegacyIds = $categories->pluck('id')->map(fn ($id) => (int) $id)->flip();

        $expectedCategories = [];
        $slugs = [];
        foreach ($products as $row) {
            $id = (int) $row->product_id;
            // E-03, "Канонічна категорія": null when legacy's category_id is
            // empty *or* points outside the 75 rental branches (a store
            // category) — the latter is new here, ADR 0016/E-01 measured
            // against all 118 categories, this measures against 75.
            $legacyCategoryId = $row->category_id !== null ? (int) $row->category_id : null;
            $expectedCategories[$id] = $legacyCategoryId !== null && $validCategoryLegacyIds->has($legacyCategoryId)
                ? $legacyCategoryId
                : null;
            // P-310: expected after production's rename, same rule as the importer.
            $slugs[$id] = RenamedProductSlugs::slugFor($id, (string) $row->url);
        }

        $appCategories = DB::table('catalogue_products as p')
            ->leftJoin('catalogue_categories as c', 'c.id', '=', 'p.catalogue_category_id')
            ->get(['p.legacy_id as legacy_id', 'c.legacy_id as related_legacy_id'])
            ->pluck('related_legacy_id', 'legacy_id')
            ->all();
        $this->checkPairs($report, 'категорія товару', $expectedCategories, $appCategories);

        $expectedFilled = count(array_filter($expectedCategories, fn ($v) => $v !== null));
        $report->check('catalogue_category_id заповнено', $expectedFilled, DB::table('catalogue_products')->whereNotNull('legacy_id')->whereNotNull('catalogue_category_id')->count());
        $report->check('catalogue_category_id порожнє', count($expectedCategories) - $expectedFilled, DB::table('catalogue_products')->whereNotNull('legacy_id')->whereNull('catalogue_category_id')->count());
        $emptyLegacyIds = array_keys(array_filter($expectedCategories, fn ($v) => $v === null));
        sort($emptyLegacyIds);
        $report->info('  товари без канонічної категорії, legacy_id: '.implode(', ', $emptyLegacyIds));

        // Invariant from docs/architecture/rental-schema.md, "Інваріант
        // канонічної категорії" — checked over the *whole* table, not a
        // sample, exactly as CLAUDE.md and the card require.
        //
        // P-129: NOT narrowed to ETL-owned products (unlike everything else here since P-128).
        // The product screen now writes the pivot row for the canonical category, so a hand-made
        // product that lost its link is a real fault and has to be caught.
        $invariantViolations = DB::table('catalogue_products as p')
            ->whereNotNull('p.catalogue_category_id')
            ->whereNotExists(function ($query) {
                $query->select(DB::raw(1))
                    ->from('catalogue_category_product as cp')
                    ->whereColumn('cp.catalogue_product_id', 'p.id')
                    ->whereColumn('cp.catalogue_category_id', 'p.catalogue_category_id');
            })
            ->count();
        $report->check('інваріант ADR 0016 (канонічна ∈ звʼязки), порушень', 0, $invariantViolations);

        $productRow = fn (int $legacyId) => DB::table('catalogue_products as p')->where('p.legacy_id', $legacyId);
        $this->checkText($report, 'slug', $slugs, $productRow, 'p.slug', $this->ownedProducts('p'));

        // P-33, docs/tasks/P-33-product-video.md: `video_url` is nullable on
        // both sides — `checkText()`'s null branch (`whereNull`) covers the
        // 140 legacy rows without a video the same way it covers a legacy
        // NULL slug, so this is one call, not a filtered subset plus a count.
        $videoUrls = [];
        foreach ($products as $row) {
            $videoUrls[(int) $row->product_id] = $this->filled($row->video_url) ? $row->video_url : null;
        }
        $expectedVideoCount = count(array_filter($videoUrls, fn ($v) => $v !== null));
        $report->check(
            'video_url заповнено (COUNT)',
            $expectedVideoCount,
            DB::table('catalogue_products')->whereNotNull('legacy_id')->whereNotNull('video_url')->count(),
        );
        $this->checkText($report, 'video_url', $videoUrls, $productRow, 'p.video_url', $this->ownedProducts('p'));

        // P-44, ADR 0024: the rental axis. Labels kept as enabled/disabled so
        // the distribution lines read as before; the app side is the boolean.
        $this->checkDistribution(
            $report,
            'is_rentable',
            $products->map(fn ($row) => $row->enabled ? 'enabled' : 'disabled'),
            $this->ownedProducts()->pluck('is_rentable')->map(fn ($v) => $v ? 'enabled' : 'disabled'),
        );

        // P-45, ADR 0024: the publication axis, from shop_product.status.
        // Expectation is rebuilt from legacy, not from the importer: the
        // domain must be exactly {0, 1} (a third value would be collapsed
        // by a boolean), the unpublished COUNT must match, and every product
        // must match one by one, so a swap between two products cannot hide
        // behind equal totals.
        $report->check(
            'shop_product.status поза {0,1} (мають бути 0)',
            0,
            $products->filter(fn ($row) => ! in_array((int) $row->product_status, [0, 1], true))->count(),
        );
        $report->check(
            'is_published=0, неопубліковані (COUNT)',
            $products->filter(fn ($row) => (int) $row->product_status === 0)->count(),
            DB::table('catalogue_products')->whereNotNull('legacy_id')->where('is_published', false)->count(),
        );
        $this->checkDistribution(
            $report,
            'is_published',
            $products->map(fn ($row) => (int) $row->product_status === 1 ? 'published' : 'unpublished'),
            DB::table('catalogue_products')->whereNotNull('legacy_id')->pluck('is_published')->map(fn ($v) => $v ? 'published' : 'unpublished'),
        );
        $expectedPublished = [];
        foreach ($products as $row) {
            $expectedPublished[(int) $row->product_id] = (int) $row->product_status === 1 ? 1 : 0;
        }
        $appPublished = DB::table('catalogue_products')
            ->whereNotNull('legacy_id')
            ->get(['legacy_id', 'is_published'])
            ->pluck('is_published', 'legacy_id')
            ->all();
        $this->checkPairs($report, 'is_published товару', $expectedPublished, $appPublished);

        $deposit = '0';
        $minDays = 0;
        $servicingDays = 0;
        foreach ($products as $row) {
            if ($row->deposit_price > 0) {
                $deposit = bcadd($deposit, (string) $row->deposit_price, 2);
            }
            if ($row->minimum_rental_days_override > 0) {
                $minDays += (int) $row->minimum_rental_days_override;
            }
            $servicingDays += (int) $row->buffer_days;
        }

        $report->check('сума застав, грн', bcadd($deposit, '0', 2), bcadd((string) $this->ownedProducts()->sum('deposit_amount'), '0', 2));
        $report->check('сума min_rental_days', $minDays, (int) $this->ownedProducts()->sum('min_rental_days'));
        $report->check('сума servicing_days', $servicingDays, (int) $this->ownedProducts()->sum('servicing_days'));
    }

    /**
     * P-34, docs/tasks/P-34-main-variant.md: `catalogue_products.main_variant_id`.
     * Runs after `checkProducts()`, but its checks are independent of it —
     * this reads `products()` for the legacy expectation (`sku_id`,
     * `main_sku_exists`) and the app database for what
     * `VariantImporter::importMainVariants()` actually wrote, since by the
     * time `rental:catalogue:verify` (or `verify-all`) runs, variants exist.
     * A run of `rental:catalogue:verify` on its own, before
     * `rental:catalogue:variants:import` has ever run, correctly reports
     * every `main_variant_id` as still unfilled rather than crashing —
     * `catalogue_product_variants` being empty is a normal, if incomplete,
     * state to reconcile against.
     *
     * @param  Collection<int, object>  $products  201 rows, sku_id/main_sku_exists included
     */
    private function checkMainVariant(ReconciliationReport $report, Collection $products): void
    {
        $report->info('-- Головний варіант (P-34) --');

        // legacy product id => expected legacy shop_product_skus.id, or null
        // when shop_product.sku_id is empty *or* dangling (main_sku_exists
        // false) — both leave main_variant_id NULL, but only the dangling
        // ones are named, per the card ("чотирьох товарів з висячим
        // посиланням... називаються у звіті за legacy_id").
        $expectedSkuId = [];
        $danglingLegacyIds = [];
        foreach ($products as $row) {
            $productId = (int) $row->product_id;
            $skuId = $row->sku_id !== null ? (int) $row->sku_id : null;

            if ($skuId === null || $skuId === 0) {
                $expectedSkuId[$productId] = null;

                continue;
            }

            if (! $row->main_sku_exists) {
                $danglingLegacyIds[] = $productId;
                $expectedSkuId[$productId] = null;

                continue;
            }

            $expectedSkuId[$productId] = $skuId;
        }
        sort($danglingLegacyIds);

        $expectedFilled = count(array_filter($expectedSkuId, fn ($v) => $v !== null));
        $report->check(
            'main_variant_id заповнено (COUNT)',
            $expectedFilled,
            DB::table('catalogue_products')->whereNotNull('legacy_id')->whereNotNull('main_variant_id')->count(),
        );
        $report->info(sprintf(
            'товари з висячим shop_product.sku_id (main_variant_id лишається NULL), legacy_id: %s (%d)',
            $danglingLegacyIds === [] ? '-' : implode(', ', $danglingLegacyIds),
            count($danglingLegacyIds),
        ));

        // Value-level, not just presence: main_variant_id must resolve to
        // the *same* legacy SKU as shop_product.sku_id — a value swapped
        // between two products would still pass the count check above.
        // `get([...])->pluck(...)`, not `Builder::pluck('v.legacy_id',
        // 'p.legacy_id')` directly — same idiom `checkProducts()` uses above
        // for `catalogue_categories.legacy_id`: both tables here have a
        // column literally named `legacy_id`, and `Builder::pluck()` keys
        // its result by the *unqualified* column name, so without the
        // explicit aliases below PDO's associative fetch collapses both
        // columns onto the same property and every row matches against
        // itself.
        $appMainSkuByProduct = DB::table('catalogue_products as p')
            ->leftJoin('catalogue_product_variants as v', 'v.id', '=', 'p.main_variant_id')
            ->whereNotNull('p.legacy_id')
            ->get(['p.legacy_id as legacy_id', 'v.legacy_id as related_legacy_id'])
            ->pluck('related_legacy_id', 'legacy_id')
            ->all();
        $this->checkPairs($report, 'main_variant_id → shop_product_skus.id', $expectedSkuId, $appMainSkuByProduct);

        // Self-consistency on the app side alone, no legacy comparison
        // needed: main_variant_id must never resolve to a variant belonging
        // to a *different* product (P-34, "жоден main_variant_id не вказує
        // на варіант чужого товару — перевір, а не припусти").
        $crossProductViolations = DB::table('catalogue_products as p')
            ->join('catalogue_product_variants as v', 'v.id', '=', 'p.main_variant_id')
            ->whereColumn('v.catalogue_product_id', '!=', 'p.id')
            ->count();
        $report->check('main_variant_id указує на варіант чужого товару, порушень', 0, $crossProductViolations);

        // Informational only — deliberately not a `check()` that can fail
        // the reconciliation. P-34: "Порахуй, у скількох товарах ціна
        // головного варіанта не дорівнює мінімальній... Якщо нуль —
        // чудово... Якщо ні — це розвилка для власника, і картка її не
        // вирішує." P-15's rule (minimum price among `new` variants,
        // `CatalogueProduct::price()`) is not changed by this number,
        // whatever it is.
        // P-64: ETL-owned variants only — a hand-made new variant is not part
        // of the legacy comparison this line reports.
        $derivedPrices = DB::table('catalogue_product_variants')
            ->whereNotNull('legacy_id')
            ->where('condition', 'new')
            ->whereNotNull('price')
            ->groupBy('catalogue_product_id')
            ->selectRaw('catalogue_product_id, MIN(price) as min_price')
            ->pluck('min_price', 'catalogue_product_id');

        $priceMismatchLegacyIds = [];
        foreach (
            DB::table('catalogue_products as p')
                ->join('catalogue_product_variants as v', 'v.id', '=', 'p.main_variant_id')
                ->get(['p.id as product_id', 'p.legacy_id', 'v.price as main_price']) as $row
        ) {
            $derived = $derivedPrices[$row->product_id] ?? null;
            $derivedStr = $derived !== null ? bcadd((string) $derived, '0', 2) : null;
            $mainStr = $row->main_price !== null ? bcadd((string) $row->main_price, '0', 2) : null;
            if ($derivedStr !== $mainStr) {
                $priceMismatchLegacyIds[] = (int) $row->legacy_id;
            }
        }
        sort($priceMismatchLegacyIds);
        $report->info(sprintf(
            'товарів, де ціна головного варіанта ≠ мінімальна серед нових варіантів (P-15 vs легасі, не помилка): %d (legacy_id: %s)',
            count($priceMismatchLegacyIds),
            $priceMismatchLegacyIds === [] ? '-' : implode(', ', $priceMismatchLegacyIds),
        ));
    }

    /**
     * `catalogue_category_product` — E-03, docs/tasks/E-03-rental-catalogue-scope.md,
     * "Звʼязки" and "Канонічна категорія". Expectation is built independently
     * from the importer: legacy links filtered to the 75 rental branches,
     * plus a forced link for a valid canonical the legacy pivot itself does
     * not carry (the one measured case, product 357) — same rule the
     * importer applies, derived here from scratch rather than trusted from
     * what got written.
     *
     * @param  Collection<int, object>  $categories  the 75 rental branches
     * @param  Collection<int, object>  $products  201 rows, for shop_product.category_id
     * @param  Collection<int, object{product_id:int, category_id:int, sort:int}>  $links  raw, 302 rows
     */
    private function checkCategoryLinks(ReconciliationReport $report, Collection $categories, Collection $products, Collection $links): void
    {
        $report->info('-- Категорія ⇄ товар --');

        $validCategoryLegacyIds = $categories->pluck('id')->map(fn ($id) => (int) $id)->flip();

        // productId => [categoryId => sort]
        $expected = [];
        $droppedLinks = [];
        foreach ($links as $link) {
            $productId = (int) $link->product_id;
            $categoryId = (int) $link->category_id;
            if (! $validCategoryLegacyIds->has($categoryId)) {
                $droppedLinks[] = ['product_id' => $productId, 'category_id' => $categoryId];

                continue;
            }
            $expected[$productId][$categoryId] = (int) $link->sort;
        }

        foreach ($products as $row) {
            $productId = (int) $row->product_id;
            $categoryId = $row->category_id !== null ? (int) $row->category_id : null;
            if ($categoryId !== null && $validCategoryLegacyIds->has($categoryId) && ! isset($expected[$productId][$categoryId])) {
                $expected[$productId][$categoryId] = 0;
            }
        }

        $expectedPairCount = array_sum(array_map('count', $expected));
        // Same scoping as the two table counts above: a link touching a row
        // the ETL does not own is reported, not counted as a mismatch.
        $unownedPairs = DB::table('catalogue_category_product as cp')
            ->join('catalogue_products as p', 'p.id', '=', 'cp.catalogue_product_id')
            ->join('catalogue_categories as c', 'c.id', '=', 'cp.catalogue_category_id')
            ->where(fn (Builder $q) => $q->whereNull('p.legacy_id')->orWhereNull('c.legacy_id'))
            ->count();
        $report->check(
            'catalogue_category_product (COUNT)',
            $expectedPairCount,
            DB::table('catalogue_category_product')->count() - $unownedPairs,
        );
        if ($unownedPairs > 0) {
            $report->info(sprintf('  звʼязків поза ETL, не звіряються: %d', $unownedPairs));
        }
        $report->info(sprintf(
            'усього звʼязків у легасі: %d, з них у магазинні категорії (відкинуто): %d',
            $links->count(),
            count($droppedLinks),
        ));
        if ($droppedLinks !== []) {
            $report->info('  відкинуті (product_id:category_id): '.implode(', ', array_map(
                fn (array $d) => "{$d['product_id']}:{$d['category_id']}",
                $droppedLinks,
            )));
        }

        // Pair-level check with sort, over the whole table, both directions
        // — a pair the app has but legacy does not is caught too, not just
        // the reverse.
        $expectedFlat = [];
        foreach ($expected as $productId => $cats) {
            foreach ($cats as $categoryId => $sort) {
                $expectedFlat["{$productId}:{$categoryId}"] = $sort;
            }
        }

        $appFlat = [];
        foreach (
            DB::table('catalogue_category_product as cp')
                ->join('catalogue_products as p', 'p.id', '=', 'cp.catalogue_product_id')
                ->join('catalogue_categories as c', 'c.id', '=', 'cp.catalogue_category_id')
                ->get(['p.legacy_id as product_legacy_id', 'c.legacy_id as category_legacy_id', 'cp.sort']) as $pair
        ) {
            if ($pair->product_legacy_id === null || $pair->category_legacy_id === null) {
                continue; // counted as $unownedPairs above, not compared
            }

            $appFlat["{$pair->product_legacy_id}:{$pair->category_legacy_id}"] = (int) $pair->sort;
        }

        $allKeys = array_unique([...array_keys($expectedFlat), ...array_keys($appFlat)]);
        $mismatchKeys = [];
        foreach ($allKeys as $key) {
            $expectedValue = $expectedFlat[$key] ?? null;
            $appValue = $appFlat[$key] ?? null;
            if ($expectedValue !== $appValue) {
                $mismatchKeys[] = $key;
            }
        }
        $report->check('звʼязки товар:категорія (з sort): збігаються', count($allKeys), count($allKeys) - count($mismatchKeys));
        if ($mismatchKeys !== []) {
            $report->info('  розбіжність (product_legacy_id:category_legacy_id): '.implode(', ', $mismatchKeys));
        }

        $expectedProductsWithCategory = count(array_filter($expected, fn (array $cats) => $cats !== []));
        $appProductsWithCategory = $this->ownedPairs()->distinct()->count('cp.catalogue_product_id');
        $report->check('товарів із категорією (COUNT)', $expectedProductsWithCategory, $appProductsWithCategory);

        $expectedCategoriesWithProducts = collect($expected)
            ->flatMap(fn (array $cats) => array_keys($cats))
            ->unique()
            ->count();
        $appCategoriesWithProducts = $this->ownedPairs()->distinct()->count('cp.catalogue_category_id');
        $report->check('категорій із товарами (COUNT)', $expectedCategoriesWithProducts, $appCategoriesWithProducts);

        // Distribution of "categories per product" — every one of the 201
        // rental products, including the ones with zero.
        $expectedCountsByProduct = $products->mapWithKeys(function ($row) use ($expected) {
            $id = (int) $row->product_id;

            return [$id => count($expected[$id] ?? [])];
        });
        // P-130: owned pairs only (as the COUNT above) — a legacy product linked by hand to our own
        // category has a pair legacy knows nothing of.
        $appCountsByProductId = $this->ownedPairs()
            ->select('cp.catalogue_product_id', DB::raw('COUNT(*) as c'))
            ->groupBy('cp.catalogue_product_id')
            ->pluck('c', 'catalogue_product_id');
        $appProductLegacyIds = $this->ownedProducts()->pluck('id', 'legacy_id');
        $appCountsByLegacyId = $appProductLegacyIds->map(
            fn ($appId) => (int) ($appCountsByProductId[$appId] ?? 0)
        );

        $this->checkDistribution(
            $report,
            'категорій на товар',
            $expectedCountsByProduct->values(),
            $appCountsByLegacyId->values(),
        );
    }

    /** Pivot rows whose product AND category are both ETL-owned (the same set `$unownedPairs` leaves, P-128). */
    private function ownedPairs(): Builder
    {
        return DB::table('catalogue_category_product as cp')
            ->join('catalogue_products as p', 'p.id', '=', 'cp.catalogue_product_id')
            ->join('catalogue_categories as c', 'c.id', '=', 'cp.catalogue_category_id')
            ->whereNotNull('p.legacy_id')
            ->whereNotNull('c.legacy_id');
    }

    /**
     * @param  array<string, array<int, string>>  $ukTexts
     */
    private function checkProductTranslations(ReconciliationReport $report, Collection $products, array $ukTexts): void
    {
        $report->info('-- Переклади товарів --');

        $expected = ['ru' => [], 'uk' => []];
        foreach ($products as $row) {
            $id = (int) $row->product_id;

            $expected['ru'][$id] = [
                'name' => $this->filled($row->prokat_name) ? $row->prokat_name : $row->product_name,
                'item_name' => $this->filled($row->product_name) ? trim($row->product_name) : null,
                'summary' => $row->product_summary,
                'description' => $this->filled($row->prokat_description) ? $row->prokat_description : $row->product_description,
                'extra_info' => $row->prokat_extra_info,
                'seo_title' => $this->filled($row->meta_title) ? $row->meta_title : null,
                'seo_description' => $this->filled($row->meta_description) ? $row->meta_description : null,
            ];

            $ukName = $this->ukName($ukTexts, $id);
            if ($ukName !== null) {
                $expected['uk'][$id] = [
                    'name' => $ukName,
                    'item_name' => isset($ukTexts['name'][$id]) ? trim($ukTexts['name'][$id]) : null,
                    'summary' => $ukTexts['summary'][$id] ?? null,
                    'description' => $ukTexts['prokat_description'][$id] ?? $ukTexts['description'][$id] ?? null,
                    'extra_info' => $ukTexts['prokat_extra_info'][$id] ?? null,
                    'seo_title' => $ukTexts['meta_title'][$id] ?? null,
                    'seo_description' => $ukTexts['meta_description'][$id] ?? null,
                ];
            }
        }

        foreach ($expected as $locale => $rows) {
            $report->check(
                "catalogue_product_translations, locale={$locale} (COUNT)",
                count($rows),
                $this->ownedProductTranslations($locale)->count(),
            );

            foreach (self::PRODUCT_TEXT_FIELDS as $field) {
                $this->checkText(
                    $report,
                    "{$field}, {$locale}",
                    array_map(fn (array $row) => $row[$field], $rows),
                    fn (int $legacyId) => DB::table('catalogue_product_translations as t')
                        ->join('catalogue_products as p', 'p.id', '=', 't.catalogue_product_id')
                        ->where('p.legacy_id', $legacyId)
                        ->where('t.locale', $locale),
                    "t.{$field}",
                    $this->ownedProductTranslations($locale),
                );
            }
        }
    }

    /** Tariffs of ETL-owned products only (P-128); the screen gives every hand-made product one. */
    private function ownedTariffs(): Builder
    {
        return DB::table('rental_tariffs as t')
            ->join('catalogue_products as p', 'p.id', '=', 't.catalogue_product_id')
            ->whereNotNull('p.legacy_id');
    }

    /** Tiers of ETL-owned products' tariffs only (P-128). */
    private function ownedTiers(): Builder
    {
        return DB::table('rental_tariff_tiers as t')
            ->join('rental_tariffs as rt', 'rt.id', '=', 't.tariff_id')
            ->join('catalogue_products as p', 'p.id', '=', 'rt.catalogue_product_id')
            ->whereNotNull('p.legacy_id');
    }

    private function checkTariffs(ReconciliationReport $report, Collection $products): void
    {
        $report->info('-- Тариф --');

        // P-47, ADR 0024: the expectation comes from legacy and from legacy
        // alone. A product enabled in legacy (`shop_prokat.enabled`) must
        // carry a tariff; a product disabled there must carry none (it may
        // legally have none, but a tariff on it is a discrepancy). Nothing
        // below asks the app which products "should" be looked at: the
        // expected side is built from `$expected`, the app side is the whole
        // tariff table, so a lost tariff cannot drop its own product out of
        // the check.
        $expected = $products->filter(fn ($row) => (bool) $row->enabled)->values();
        $expectedIds = $expected->pluck('product_id')->map(fn ($id) => (int) $id)->all();

        $tiers = 0;
        $tierSum = 0;
        $priceNextSum = 0;
        foreach ($expected as $row) {
            for ($day = 1; $day <= 14; $day++) {
                $price = (int) $row->{"price_{$day}"};
                if ($price > 0) {
                    $tiers++;
                    $tierSum += $price;
                }
            }
            $priceNextSum += (int) $row->price_next;
        }

        $appTariffIds = DB::table('rental_tariffs as t')
            ->join('catalogue_products as p', 'p.id', '=', 't.catalogue_product_id')
            ->whereNotNull('p.legacy_id')
            ->select('p.legacy_id as product_legacy_id')
            ->pluck('product_legacy_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $report->check(
            'rental_tariffs (COUNT)',
            count($expectedIds),
            $this->ownedTariffs()->count(),
        );

        $missing = array_values(array_diff($expectedIds, $appTariffIds));
        $report->check('увімкнені в легасі без тарифу (мають бути 0)', 0, count($missing));
        if ($missing !== []) {
            $report->info('  розбіжність, legacy_id: '.implode(', ', $missing));
        }

        $extra = array_values(array_diff($appTariffIds, $expectedIds));
        $report->check('тарифи в товарів, вимкнених у легасі (мають бути 0)', 0, count($extra));
        if ($extra !== []) {
            $report->info('  розбіжність, legacy_id: '.implode(', ', $extra));
        }

        $report->check('rental_tariff_tiers (COUNT)', $tiers, $this->ownedTiers()->count());
        $report->check(
            'сума price_1..price_14, грн',
            bcadd((string) $tierSum, '0', 2),
            bcadd((string) $this->ownedTiers()->sum('t.price'), '0', 2),
        );
        $report->check(
            'сума price_next, грн',
            bcadd((string) $priceNextSum, '0', 2),
            bcadd((string) $this->ownedTariffs()->sum('t.price_next'), '0', 2),
        );

        $this->checkDistribution(
            $report,
            'weekend_mode',
            $expected->map(fn ($row) => match ((int) $row->weekend_mode) {
                1 => 'enabled',
                0 => 'disabled',
                default => 'null',
            }),
            $this->ownedTariffs()->pluck('t.weekend_mode')->map(fn ($value) => $value ?? 'null'),
        );
    }

    /**
     * One text column checked against legacy: the sum of character lengths
     * over the whole scope, then every expected value one by one with
     * `LIKE BINARY`. `LIKE BINARY` rather than `=`: the app collation
     * `utf8mb4_uca1400_ai_ci` is diacritic-insensitive (CLAUDE.md), so `=`
     * would call `Ñ` and `N` equal.
     *
     * @param  array<int, ?string>  $expected  legacy id => value; null means the column must be NULL
     * @param  Closure(int): Builder  $row  the app row for a legacy id
     */
    private function checkText(
        ReconciliationReport $report,
        string $label,
        array $expected,
        Closure $row,
        string $column,
        Builder $scope,
    ): void {
        $legacyLength = 0;
        $mismatches = [];

        foreach ($expected as $legacyId => $value) {
            $legacyLength += $value === null ? 0 : mb_strlen($value);

            $query = $row($legacyId);
            $matches = $value === null
                ? $query->whereNull($column)->exists()
                : $query->whereRaw("{$column} LIKE BINARY ?", [$this->escapeLike($value)])->exists();

            if (! $matches) {
                $mismatches[] = $legacyId;
            }
        }

        $appLength = (int) $scope->sum(DB::raw("CHAR_LENGTH({$column})"));

        $report->check("{$label}: сума довжин", $legacyLength, $appLength);
        $report->check("{$label}: значень збігається", count($expected), count($expected) - count($mismatches));
        if ($mismatches !== []) {
            $report->info('  розбіжність, legacy_id: '.implode(', ', $mismatches));
        }
    }

    /**
     * @param  array<int, ?int>  $expected  legacy id => related legacy id
     * @param  array<int|string, int|string|null>  $actual
     */
    private function checkPairs(ReconciliationReport $report, string $label, array $expected, array $actual): void
    {
        $mismatches = [];
        foreach ($expected as $legacyId => $relatedId) {
            if (! array_key_exists($legacyId, $actual)) {
                $mismatches[] = $legacyId;

                continue;
            }
            $appRelatedId = $actual[$legacyId] !== null ? (int) $actual[$legacyId] : null;
            if ($appRelatedId !== $relatedId) {
                $mismatches[] = $legacyId;
            }
        }

        $report->check("{$label}: збігається", count($expected), count($expected) - count($mismatches));
        if ($mismatches !== []) {
            $report->info('  розбіжність, legacy_id: '.implode(', ', $mismatches));
        }
    }

    private function checkDistribution(ReconciliationReport $report, string $label, Collection $expected, Collection $actual): void
    {
        $expectedCounts = $expected->countBy()->sortKeys()->all();
        $actualCounts = $actual->countBy()->sortKeys()->all();

        foreach (array_unique([...array_keys($expectedCounts), ...array_keys($actualCounts)]) as $value) {
            $report->check("{$label}={$value} (COUNT)", $expectedCounts[$value] ?? 0, $actualCounts[$value] ?? 0);
        }
    }

    /**
     * P-128: the app side of every product-level check. A product with an empty `legacy_id` was made by
     * hand (ADR 0029, "Звуження") and has no legacy counterpart, so it must not be summed or counted
     * against an expectation built from legacy alone. The expected side is NOT touched: adding our own
     * rows to it would compare our state with our state (P-47).
     */
    private function ownedProducts(string $alias = ''): Builder
    {
        return $alias === ''
            ? DB::table('catalogue_products')->whereNotNull('legacy_id')
            : DB::table("catalogue_products as {$alias}")->whereNotNull("{$alias}.legacy_id");
    }

    /** Translations of ETL-owned products only (P-128). */
    private function ownedProductTranslations(string $locale): Builder
    {
        return DB::table('catalogue_product_translations as t')
            ->join('catalogue_products as p', 'p.id', '=', 't.catalogue_product_id')
            ->whereNotNull('p.legacy_id')
            ->where('t.locale', $locale);
    }

    /**
     * P-130: translations of ETL-owned categories only (the same narrowing P-128 did for products). A
     * category with an empty `legacy_id` was made by hand and has no legacy counterpart; its translations
     * must not be counted or summed against an expectation built from legacy alone. The expected side is
     * NOT touched (P-47). Null `$locale` = both languages.
     */
    private function ownedCategoryTranslations(?string $locale = null): Builder
    {
        $query = DB::table('catalogue_category_translations as t')
            ->join('catalogue_categories as c', 'c.id', '=', 't.catalogue_category_id')
            ->whereNotNull('c.legacy_id');

        return $locale === null ? $query : $query->where('t.locale', $locale);
    }

    private function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $value);
    }

    /**
     * @param  array<string, array<int, string>>  $ukTexts
     */
    private function reportSideNotes(ReconciliationReport $report, Collection $products, array $ukTexts): void
    {
        $report->info('-- Окремо (не помилка) --');

        $zeroTariffEnabled = [];
        $publishedZeroTariff = 0;
        foreach ($products as $row) {
            if (! $row->enabled) {
                continue;
            }
            $sum = (int) $row->price_next;
            for ($day = 1; $day <= 14; $day++) {
                $sum += (int) $row->{"price_{$day}"};
            }
            if ($sum === 0) {
                $zeroTariffEnabled[] = (int) $row->product_id;
                if ((int) $row->product_status === 1) {
                    $publishedZeroTariff++;
                }
            }
        }
        $report->info(sprintf(
            'увімкнені товари з повністю нульовим тарифом: %d (id: %s), з них опубліковано: %d',
            count($zeroTariffEnabled),
            implode(', ', $zeroTariffEnabled),
            $publishedZeroTariff,
        ));

        $withoutUk = $products->filter(fn ($row) => $this->ukName($ukTexts, (int) $row->product_id) === null)->count();
        $report->info(sprintf('товари без українського перекладу: %d з %d', $withoutUk, $products->count()));

        // P-96: uk SEO that has nowhere to go (no uk name -> no uk row).
        $inScope = $products->pluck('product_id')->map(fn ($id) => (int) $id)->flip();
        foreach (['meta_title', 'meta_description'] as $subtype) {
            $all = $ukTexts[$subtype] ?? [];
            $orphans = array_filter(
                array_keys($all),
                fn (int $id) => $inScope->has($id) && $this->ukName($ukTexts, $id) === null,
            );
            $report->info(sprintf(
                'uk %s: у легасі %d, поза зоною імпорту %d, без українського імені (не перенесено) %d',
                $subtype,
                count($all),
                count(array_filter(array_keys($all), fn (int $id) => ! $inScope->has($id))),
                count($orphans),
            ));
        }

        $withoutCategory = $products->filter(fn ($row) => $row->category_id === null)->pluck('product_id')->all();
        $report->info(sprintf('товари без категорії в легасі: %d (id: %s)', count($withoutCategory), implode(', ', $withoutCategory)));

        $storeOnly = $this->legacy->storeOnlyProducts();
        $report->info(sprintf(
            'shop_product total=%d, без конфігурації прокату (залишки клону 2018)=%d, з них опубліковано=%d',
            $this->legacy->storeProductTotal(),
            $storeOnly->count(),
            $storeOnly->filter(fn ($row) => (int) $row->status === 1)->count(),
        ));
    }

    /**
     * @param  array<string, array<int, string>>  $ukTexts
     */
    private function ukName(array $ukTexts, int $productId): ?string
    {
        return $ukTexts['prokat_name'][$productId] ?? $ukTexts['name'][$productId] ?? null;
    }

    private function filled(?string $value): bool
    {
        return $value !== null && trim($value) !== '';
    }

    /**
     * A row with `legacy_id IS NULL` was created by a human, not by this ETL.
     * The import never writes or deletes one (`pruneStoreCategories()` is
     * scoped to `whereNotNull('legacy_id')`), so the reconciliation must not
     * count one as a discrepancy either — it reports it and moves on.
     */
    private function reportUnowned(ReconciliationReport $report, string $table): void
    {
        $count = DB::table($table)->whereNull('legacy_id')->count();

        if ($count > 0) {
            $report->info(sprintf('  рядків поза ETL (legacy_id IS NULL), не звіряються: %d', $count));
        }
    }
}
