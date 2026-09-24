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
 */
class CatalogueReconciler
{
    private const PRODUCT_TEXT_FIELDS = ['name', 'summary', 'description', 'extra_info'];

    public function __construct(private readonly LegacyCatalogueSource $legacy) {}

    public function run(): ReconciliationReport
    {
        $report = new ReconciliationReport;

        $categories = $this->legacy->categories();
        $ukCategoryNames = $this->legacy->categoryUkNames();
        $products = $this->legacy->products();
        $ukTexts = $this->legacy->productUkTexts();
        $skuCodes = $this->legacy->productSkuCodes();
        $usedPriceSkus = $this->legacy->productUsedPriceSkus();
        $categoryLinks = $this->legacy->productCategoryLinks();

        $this->checkCategories($report, $categories, $ukCategoryNames);
        $this->checkProducts($report, $products, $skuCodes, $categories, $usedPriceSkus);
        $this->checkCategoryLinks($report, $categories, $products, $categoryLinks);
        $this->checkPrices($report, $products, $usedPriceSkus);
        $this->checkProductTranslations($report, $products, $ukTexts);
        $this->checkTariffs($report, $products);
        $this->reportSideNotes($report, $products, $ukTexts);

        return $report;
    }

    private function checkCategories(ReconciliationReport $report, Collection $categories, array $ukNames): void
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
                DB::table('catalogue_category_translations')->where('locale', $locale)->count(),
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
                DB::table('catalogue_category_translations as t')->where('t.locale', $locale),
            );
        }
    }

    /**
     * @param  array<int, list<string>>  $skuCodes
     * @param  Collection<int, object>  $categories  the 75 rental branches — canonical must be among them (E-03)
     * @param  array<int, list<object>>  $usedPriceSkus
     */
    private function checkProducts(ReconciliationReport $report, Collection $products, array $skuCodes, Collection $categories, array $usedPriceSkus): void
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
        $articles = [];
        // E-04, docs/tasks/E-04-product-identifiers-etl.md: products whose
        // б/в-marked SKUs carry more than one distinct code — `article`
        // still gets the code of the used_price SKU, but the others are
        // named here rather than dropped silently.
        $articleConflicts = [];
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
            $slugs[$id] = $row->url;

            $resolution = LegacyArticlePolicy::resolve($usedPriceSkus[$id] ?? [], $skuCodes[$id] ?? []);
            $articles[$id] = $resolution->article;
            if ($resolution->conflict) {
                $articleConflicts[] = $id;
            }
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
        $this->checkText($report, 'slug', $slugs, $productRow, 'p.slug', DB::table('catalogue_products as p'));
        $this->checkText($report, 'article', $articles, $productRow, 'p.article', DB::table('catalogue_products as p'));

        // E-04, "Готово, коли": the exact count of products with a filled
        // article, not just that every individual value matches (checkText
        // above already proves that).
        $expectedArticlesFilled = count(array_filter($articles, fn ($value) => $value !== null));
        $report->check(
            'article заповнено (COUNT)',
            $expectedArticlesFilled,
            DB::table('catalogue_products')->whereNotNull('legacy_id')->whereNotNull('article')->count(),
        );

        sort($articleConflicts);
        $report->info(sprintf(
            'товари з різними кодами серед б/в-артикулів (id): %s (%d)',
            implode(', ', $articleConflicts),
            count($articleConflicts),
        ));

        $this->checkDistribution(
            $report,
            'status',
            $products->map(fn ($row) => $row->enabled ? 'enabled' : 'disabled'),
            DB::table('catalogue_products')->pluck('status'),
        );

        $deposit = '0';
        $minDays = 0;
        $maxQuantity = 0;
        $servicingDays = 0;
        foreach ($products as $row) {
            if ($row->deposit_price > 0) {
                $deposit = bcadd($deposit, (string) $row->deposit_price, 2);
            }
            if ($row->minimum_rental_days_override > 0) {
                $minDays += (int) $row->minimum_rental_days_override;
            }
            $maxQuantity += (int) $row->maximum_quantity;
            $servicingDays += (int) $row->buffer_days;
        }

        $report->check('сума застав, грн', bcadd($deposit, '0', 2), bcadd((string) DB::table('catalogue_products')->sum('deposit_amount'), '0', 2));
        $report->check('сума min_rental_days', $minDays, (int) DB::table('catalogue_products')->sum('min_rental_days'));
        $report->check('сума max_quantity', $maxQuantity, (int) DB::table('catalogue_products')->sum('max_quantity'));
        $report->check('сума servicing_days', $servicingDays, (int) DB::table('catalogue_products')->sum('servicing_days'));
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
                ->get(['p.legacy_id as product_legacy_id', 'c.legacy_id as category_legacy_id', 'cp.sort'])
            as $pair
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
        $appProductsWithCategory = DB::table('catalogue_category_product')->distinct()->count('catalogue_product_id');
        $report->check('товарів із категорією (COUNT)', $expectedProductsWithCategory, $appProductsWithCategory);

        $expectedCategoriesWithProducts = collect($expected)
            ->flatMap(fn (array $cats) => array_keys($cats))
            ->unique()
            ->count();
        $appCategoriesWithProducts = DB::table('catalogue_category_product')->distinct()->count('catalogue_category_id');
        $report->check('категорій із товарами (COUNT)', $expectedCategoriesWithProducts, $appCategoriesWithProducts);

        // Distribution of "categories per product" — every one of the 201
        // rental products, including the ones with zero.
        $expectedCountsByProduct = $products->mapWithKeys(function ($row) use ($expected) {
            $id = (int) $row->product_id;

            return [$id => count($expected[$id] ?? [])];
        });
        $appCountsByProductId = DB::table('catalogue_category_product')
            ->select('catalogue_product_id', DB::raw('COUNT(*) as c'))
            ->groupBy('catalogue_product_id')
            ->pluck('c', 'catalogue_product_id');
        $appProductLegacyIds = DB::table('catalogue_products')->pluck('id', 'legacy_id');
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

    /**
     * E-02: docs/tasks/E-02-rental-prices-etl.md. `price` and `used_price`
     * against legacy, never against what the importer decided — same rule
     * independently: `price` from `shop_product.price` (0 -> null),
     * `used_price` from `LegacyUsedPricePolicy::usedPrice()` over the same
     * SKU rows the importer reads, computed here from scratch.
     *
     * @param  array<int, list<object>>  $usedPriceSkus
     */
    private function checkPrices(ReconciliationReport $report, Collection $products, array $usedPriceSkus): void
    {
        $report->info('-- Ціни --');

        $expectedPrice = [];
        $expectedUsedPrice = [];
        $priceFilled = 0;
        $usedPriceFilled = 0;
        $priceSum = '0';
        $usedPriceSum = '0';

        foreach ($products as $row) {
            $id = (int) $row->product_id;

            $price = $row->product_price > 0 ? $this->money($row->product_price) : null;
            $expectedPrice[$id] = $price;
            if ($price !== null) {
                $priceFilled++;
                $priceSum = bcadd($priceSum, $price, 2);
            }

            $used = LegacyUsedPricePolicy::usedPrice($usedPriceSkus[$id] ?? []);
            $usedStr = $used !== null ? $this->money($used) : null;
            $expectedUsedPrice[$id] = $usedStr;
            if ($usedStr !== null) {
                $usedPriceFilled++;
                $usedPriceSum = bcadd($usedPriceSum, $usedStr, 2);
            }
        }

        $report->check('товарів із заповненою price', $priceFilled, DB::table('catalogue_products')->whereNotNull('price')->count());
        $report->check('сума price, грн', bcadd($priceSum, '0', 2), bcadd((string) DB::table('catalogue_products')->sum('price'), '0', 2));
        $report->check('товарів із заповненою used_price', $usedPriceFilled, DB::table('catalogue_products')->whereNotNull('used_price')->count());
        $report->check('сума used_price, грн', bcadd($usedPriceSum, '0', 2), bcadd((string) DB::table('catalogue_products')->sum('used_price'), '0', 2));

        $appPrices = $this->moneyByLegacyId('price');
        $this->checkMoneyPairs($report, 'price товару', $expectedPrice, $appPrices);

        $appUsedPrices = $this->moneyByLegacyId('used_price');
        $this->checkMoneyPairs($report, 'used_price товару', $expectedUsedPrice, $appUsedPrices);
    }

    /**
     * @return array<int, ?string>
     */
    private function moneyByLegacyId(string $column): array
    {
        return DB::table('catalogue_products')
            ->pluck($column, 'legacy_id')
            ->map(fn ($value) => $value !== null ? $this->money($value) : null)
            ->all();
    }

    private function money(mixed $value): string
    {
        return bcadd((string) $value, '0', 2);
    }

    /**
     * Per-row check for nullable money values: every legacy id's expected
     * value must match the app's exactly, not just the aggregate sum — a
     * sum can stay right by accident (two values swapped, or one raised
     * while another is lowered by the same amount).
     *
     * @param  array<int, ?string>  $expected  legacy id => value, "0.00"-formatted or null
     * @param  array<int, ?string>  $actual
     */
    private function checkMoneyPairs(ReconciliationReport $report, string $label, array $expected, array $actual): void
    {
        $mismatches = [];
        foreach ($expected as $legacyId => $value) {
            if (! array_key_exists($legacyId, $actual) || $actual[$legacyId] !== $value) {
                $mismatches[] = $legacyId;
            }
        }

        $report->check("{$label}: збігається", count($expected), count($expected) - count($mismatches));
        if ($mismatches !== []) {
            $report->info('  розбіжність, legacy_id: '.implode(', ', $mismatches));
        }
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
                'summary' => $row->product_summary,
                'description' => $this->filled($row->prokat_description) ? $row->prokat_description : $row->product_description,
                'extra_info' => $row->prokat_extra_info,
            ];

            $ukName = $this->ukName($ukTexts, $id);
            if ($ukName !== null) {
                $expected['uk'][$id] = [
                    'name' => $ukName,
                    'summary' => $ukTexts['summary'][$id] ?? null,
                    'description' => $ukTexts['prokat_description'][$id] ?? $ukTexts['description'][$id] ?? null,
                    'extra_info' => $ukTexts['prokat_extra_info'][$id] ?? null,
                ];
            }
        }

        foreach ($expected as $locale => $rows) {
            $report->check(
                "catalogue_product_translations, locale={$locale} (COUNT)",
                count($rows),
                DB::table('catalogue_product_translations')->where('locale', $locale)->count(),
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
                    DB::table('catalogue_product_translations as t')->where('t.locale', $locale),
                );
            }
        }
    }

    private function checkTariffs(ReconciliationReport $report, Collection $products): void
    {
        $report->info('-- Тариф --');

        $tiers = 0;
        $tierSum = 0;
        $priceNextSum = 0;
        foreach ($products as $row) {
            for ($day = 1; $day <= 14; $day++) {
                $price = (int) $row->{"price_{$day}"};
                if ($price > 0) {
                    $tiers++;
                    $tierSum += $price;
                }
            }
            $priceNextSum += (int) $row->price_next;
        }

        $report->check('rental_tariffs (COUNT)', $products->count(), DB::table('rental_tariffs')->count());
        $report->check('rental_tariff_tiers (COUNT)', $tiers, DB::table('rental_tariff_tiers')->count());
        $report->check(
            'сума price_1..price_14, грн',
            bcadd((string) $tierSum, '0', 2),
            bcadd((string) DB::table('rental_tariff_tiers')->sum('price'), '0', 2),
        );
        $report->check(
            'сума price_next, грн',
            bcadd((string) $priceNextSum, '0', 2),
            bcadd((string) DB::table('rental_tariffs')->sum('price_next'), '0', 2),
        );

        $this->checkDistribution(
            $report,
            'weekend_mode',
            $products->map(fn ($row) => match ((int) $row->weekend_mode) {
                1 => 'enabled',
                0 => 'disabled',
                default => 'null',
            }),
            DB::table('rental_tariffs')->pluck('weekend_mode')->map(fn ($value) => $value ?? 'null'),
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
