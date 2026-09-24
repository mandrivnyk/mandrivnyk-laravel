<?php

namespace App\Modules\Rental\Etl;

use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * `rental:catalogue:verify` — docs/tasks/E-01-rental-catalogue-etl.md,
 * "Звірка — обовʼязкова частина задачі".
 *
 * Every expectation is derived from the legacy database by the card's
 * transformation rules, never from what the importer did or decided: no
 * legacy row is excused from the comparison. Anything the import failed to
 * carry over in full — a missing row, a truncated or altered text, a lost
 * sum — is a mismatch and fails the command.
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

        $this->checkCategories($report, $categories, $ukCategoryNames);
        $this->checkProducts($report, $products, $skuCodes);
        $this->checkPrices($report, $products, $usedPriceSkus);
        $this->checkProductTranslations($report, $products, $ukTexts);
        $this->checkTariffs($report, $products);
        $this->reportSideNotes($report, $products, $ukTexts);

        return $report;
    }

    private function checkCategories(ReconciliationReport $report, Collection $categories, array $ukNames): void
    {
        $report->info('-- Категорії --');
        $report->check('rental_categories (COUNT)', $categories->count(), DB::table('rental_categories')->count());

        $expectedParents = [];
        foreach ($categories as $row) {
            $expectedParents[(int) $row->id] = (int) $row->parent_id !== 0 ? (int) $row->parent_id : null;
        }
        $appParents = DB::table('rental_categories as c')
            ->leftJoin('rental_categories as p', 'p.id', '=', 'c.parent_id')
            ->get(['c.legacy_id as legacy_id', 'p.legacy_id as related_legacy_id'])
            ->pluck('related_legacy_id', 'legacy_id')
            ->all();
        $this->checkPairs($report, 'дерево: батьківська категорія', $expectedParents, $appParents);

        $expectedActive = $categories->filter(fn ($row) => (bool) $row->status)->count();
        $report->check('активних категорій', $expectedActive, DB::table('rental_categories')->where('is_active', true)->count());

        $ru = [];
        foreach ($categories as $row) {
            $ru[(int) $row->id] = $row->name;
        }

        foreach (['ru' => $ru, 'uk' => $ukNames] as $locale => $names) {
            $report->check(
                "rental_category_translations, locale={$locale} (COUNT)",
                count($names),
                DB::table('rental_category_translations')->where('locale', $locale)->count(),
            );
            $this->checkText(
                $report,
                "назва категорії, {$locale}",
                $names,
                fn (int $legacyId) => DB::table('rental_category_translations as t')
                    ->join('rental_categories as c', 'c.id', '=', 't.rental_category_id')
                    ->where('c.legacy_id', $legacyId)
                    ->where('t.locale', $locale),
                't.name',
                DB::table('rental_category_translations as t')->where('t.locale', $locale),
            );
        }
    }

    /**
     * @param  array<int, list<string>>  $skuCodes
     */
    private function checkProducts(ReconciliationReport $report, Collection $products, array $skuCodes): void
    {
        $report->info('-- Товари --');
        $report->check('rental_products (COUNT)', $products->count(), DB::table('rental_products')->count());

        $expectedCategories = [];
        $slugs = [];
        $articles = [];
        foreach ($products as $row) {
            $id = (int) $row->product_id;
            $expectedCategories[$id] = $row->category_id !== null ? (int) $row->category_id : null;
            $slugs[$id] = $row->url;
            $codes = $skuCodes[$id] ?? [];
            $articles[$id] = count($codes) === 1 && $this->filled($codes[0]) ? $codes[0] : null;
        }

        $appCategories = DB::table('rental_products as p')
            ->leftJoin('rental_categories as c', 'c.id', '=', 'p.rental_category_id')
            ->get(['p.legacy_id as legacy_id', 'c.legacy_id as related_legacy_id'])
            ->pluck('related_legacy_id', 'legacy_id')
            ->all();
        $this->checkPairs($report, 'категорія товару', $expectedCategories, $appCategories);

        $productRow = fn (int $legacyId) => DB::table('rental_products as p')->where('p.legacy_id', $legacyId);
        $this->checkText($report, 'slug', $slugs, $productRow, 'p.slug', DB::table('rental_products as p'));
        $this->checkText($report, 'article', $articles, $productRow, 'p.article', DB::table('rental_products as p'));

        $this->checkDistribution(
            $report,
            'status',
            $products->map(fn ($row) => $row->enabled ? 'enabled' : 'disabled'),
            DB::table('rental_products')->pluck('status'),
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

        $report->check('сума застав, грн', bcadd($deposit, '0', 2), bcadd((string) DB::table('rental_products')->sum('deposit_amount'), '0', 2));
        $report->check('сума min_rental_days', $minDays, (int) DB::table('rental_products')->sum('min_rental_days'));
        $report->check('сума max_quantity', $maxQuantity, (int) DB::table('rental_products')->sum('max_quantity'));
        $report->check('сума servicing_days', $servicingDays, (int) DB::table('rental_products')->sum('servicing_days'));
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

        $report->check('товарів із заповненою price', $priceFilled, DB::table('rental_products')->whereNotNull('price')->count());
        $report->check('сума price, грн', bcadd($priceSum, '0', 2), bcadd((string) DB::table('rental_products')->sum('price'), '0', 2));
        $report->check('товарів із заповненою used_price', $usedPriceFilled, DB::table('rental_products')->whereNotNull('used_price')->count());
        $report->check('сума used_price, грн', bcadd($usedPriceSum, '0', 2), bcadd((string) DB::table('rental_products')->sum('used_price'), '0', 2));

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
        return DB::table('rental_products')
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
                "rental_product_translations, locale={$locale} (COUNT)",
                count($rows),
                DB::table('rental_product_translations')->where('locale', $locale)->count(),
            );

            foreach (self::PRODUCT_TEXT_FIELDS as $field) {
                $this->checkText(
                    $report,
                    "{$field}, {$locale}",
                    array_map(fn (array $row) => $row[$field], $rows),
                    fn (int $legacyId) => DB::table('rental_product_translations as t')
                        ->join('rental_products as p', 'p.id', '=', 't.rental_product_id')
                        ->where('p.legacy_id', $legacyId)
                        ->where('t.locale', $locale),
                    "t.{$field}",
                    DB::table('rental_product_translations as t')->where('t.locale', $locale),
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
}
