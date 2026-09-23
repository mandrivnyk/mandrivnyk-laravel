<?php

namespace App\Modules\Rental\Etl;

use App\Modules\Rental\Models\RentalCategory;
use App\Modules\Rental\Models\RentalCategoryTranslation;
use App\Modules\Rental\Models\RentalProduct;
use App\Modules\Rental\Models\RentalProductTranslation;
use App\Modules\Rental\Models\RentalTariff;
use App\Modules\Rental\Models\RentalTariffTier;
use Illuminate\Support\Facades\DB;

/**
 * `rental:catalogue:verify` — docs/tasks/E-01-rental-catalogue-etl.md,
 * "Звірка — обовʼязкова частина задачі". Independent of
 * `CatalogueImporter`: re-derives what *should* be true from the legacy
 * database on every run rather than trusting the importer's own bookkeeping,
 * so a bug shared between import and verify can't hide itself.
 */
class CatalogueReconciler
{
    public function __construct(private readonly LegacyCatalogueSource $legacy) {}

    public function run(): ReconciliationReport
    {
        $report = new ReconciliationReport;

        $legacyCategories = $this->legacy->categories();
        $ukCategoryNames = $this->legacy->categoryUkNames();
        $legacyProducts = $this->legacy->products();
        $ukProductTexts = $this->legacy->productUkTexts();

        $skipped = [];
        $importedLegacyProductIds = [];
        foreach ($legacyProducts as $row) {
            if ($row->category_id === null) {
                $skipped[(int) $row->product_id] = 'missing shop_product.category_id';

                continue;
            }
            $importedLegacyProductIds[] = (int) $row->product_id;
        }

        $this->checkCategories($report, $legacyCategories, $ukCategoryNames);
        $this->checkProducts($report, $legacyProducts, $skipped, $importedLegacyProductIds, $ukProductTexts);
        $this->checkTariffsAndMoney($report, $legacyProducts, $skipped);
        $this->checkCyrillic($report, $legacyCategories, $ukCategoryNames, $legacyProducts, $skipped, $ukProductTexts);
        $this->reportSideNotes($report, $legacyProducts, $skipped, $importedLegacyProductIds, $ukProductTexts);

        return $report;
    }

    private function checkCategories(ReconciliationReport $report, $legacyCategories, array $ukNames): void
    {
        $report->info('-- Категорії --');
        $report->check('rental_categories (COUNT)', $legacyCategories->count(), RentalCategory::whereNotNull('legacy_id')->count());
        $report->check(
            'rental_category_translations, locale=ru (COUNT)',
            $legacyCategories->count(),
            RentalCategoryTranslation::where('locale', 'ru')->count(),
        );
        $report->check(
            'rental_category_translations, locale=uk (COUNT)',
            count($ukNames),
            RentalCategoryTranslation::where('locale', 'uk')->count(),
        );
    }

    private function checkProducts(
        ReconciliationReport $report,
        $legacyProducts,
        array $skipped,
        array $importedLegacyProductIds,
        array $ukProductTexts,
    ): void {
        $expectedImported = count($importedLegacyProductIds);

        $report->info('-- Товари --');
        $report->info(sprintf(
            'legacy shop_prokat total=%d, пропущено без категорії=%d (%s), очікується перенесених=%d',
            $legacyProducts->count(),
            count($skipped),
            implode(', ', array_keys($skipped)),
            $expectedImported,
        ));
        $report->check('rental_products (COUNT)', $expectedImported, RentalProduct::whereNotNull('legacy_id')->count());

        $expectedUk = 0;
        foreach ($importedLegacyProductIds as $productId) {
            if ($this->ukName($ukProductTexts, $productId) !== null) {
                $expectedUk++;
            }
        }

        $report->check(
            'rental_product_translations, locale=ru (COUNT)',
            $expectedImported,
            RentalProductTranslation::where('locale', 'ru')->count(),
        );
        $report->check(
            'rental_product_translations, locale=uk (COUNT)',
            $expectedUk,
            RentalProductTranslation::where('locale', 'uk')->count(),
        );
    }

    private function checkTariffsAndMoney(ReconciliationReport $report, $legacyProducts, array $skipped): void
    {
        $report->info('-- Тариф --');

        $expectedTariffs = 0;
        $expectedTiers = 0;
        $legacySum = '0.00';

        foreach ($legacyProducts as $row) {
            if (array_key_exists((int) $row->product_id, $skipped)) {
                continue;
            }
            $expectedTariffs++;

            $rowSum = (int) $row->price_next;
            for ($day = 1; $day <= 14; $day++) {
                $price = (int) $row->{"price_{$day}"};
                if ($price > 0) {
                    $expectedTiers++;
                }
                $rowSum += $price;
            }
            $legacySum = bcadd($legacySum, (string) $rowSum, 2);
        }

        $report->check('rental_tariffs (COUNT)', $expectedTariffs, RentalTariff::whereNotNull('legacy_id')->count());
        $report->check('rental_tariff_tiers (COUNT)', $expectedTiers, RentalTariffTier::count());

        $appSum = bcadd(
            (string) RentalTariffTier::sum('price'),
            (string) RentalTariff::sum('price_next'),
            2,
        );
        $report->check('сума price_1..price_14 + price_next, грн (до копійки)', $legacySum, $appSum);
    }

    private function checkCyrillic(
        ReconciliationReport $report,
        $legacyCategories,
        array $ukCategoryNames,
        $legacyProducts,
        array $skipped,
        array $ukProductTexts,
    ): void {
        $report->info('-- Кирилиця (LIKE BINARY) --');

        $checked = 0;
        $mismatches = [];

        foreach ($legacyCategories as $row) {
            $categoryId = RentalCategory::where('legacy_id', $row->id)->value('id');
            if ($categoryId === null) {
                continue;
            }

            $checked++;
            if (! $this->binaryMatches('rental_category_translations', 'rental_category_id', $categoryId, 'ru', 'name', $row->name)) {
                $mismatches[] = "category legacy_id={$row->id} locale=ru name";
            }

            $ukName = $ukCategoryNames[(int) $row->id] ?? null;
            if ($ukName !== null) {
                $checked++;
                if (! $this->binaryMatches('rental_category_translations', 'rental_category_id', $categoryId, 'uk', 'name', $ukName)) {
                    $mismatches[] = "category legacy_id={$row->id} locale=uk name";
                }
            }
        }

        foreach ($legacyProducts as $row) {
            $productId = (int) $row->product_id;
            if (array_key_exists($productId, $skipped)) {
                continue;
            }

            $appProductId = RentalProduct::where('legacy_id', $productId)->value('id');
            if ($appProductId === null) {
                continue;
            }

            $ruName = $this->filled($row->prokat_name) ? $row->prokat_name : $row->product_name;
            $ruDescription = $this->filled($row->prokat_description) ? $row->prokat_description : $row->product_description;

            $checked++;
            if (! $this->binaryMatches('rental_product_translations', 'rental_product_id', $appProductId, 'ru', 'name', $ruName)) {
                $mismatches[] = "product legacy_id={$productId} locale=ru name";
            }
            if ($ruDescription !== null) {
                $checked++;
                if (! $this->binaryMatches('rental_product_translations', 'rental_product_id', $appProductId, 'ru', 'description', $ruDescription)) {
                    $mismatches[] = "product legacy_id={$productId} locale=ru description";
                }
            }

            $ukName = $this->ukName($ukProductTexts, $productId);
            if ($ukName !== null) {
                $checked++;
                if (! $this->binaryMatches('rental_product_translations', 'rental_product_id', $appProductId, 'uk', 'name', $ukName)) {
                    $mismatches[] = "product legacy_id={$productId} locale=uk name";
                }

                $ukDescription = $ukProductTexts['prokat_description'][$productId] ?? $ukProductTexts['description'][$productId] ?? null;
                if ($ukDescription !== null) {
                    $checked++;
                    if (! $this->binaryMatches('rental_product_translations', 'rental_product_id', $appProductId, 'uk', 'description', $ukDescription)) {
                        $mismatches[] = "product legacy_id={$productId} locale=uk description";
                    }
                }
            }
        }

        $report->check('кирилиця, зіставлень без розбіжностей', $checked, $checked - count($mismatches));
        if ($mismatches !== []) {
            foreach ($mismatches as $mismatch) {
                $report->info("  розбіжність: {$mismatch}");
            }
        }
    }

    /**
     * `LIKE BINARY` on purpose (not `=`): the app database's default
     * collation is `utf8mb4_uca1400_ai_ci`, diacritic-insensitive
     * (CLAUDE.md) — an ordinary `=` comparison would call `Ñ` and `N` equal
     * and hide exactly the corruption this check exists to catch.
     */
    private function binaryMatches(string $table, string $foreignKey, int $entityId, string $locale, string $column, string $expected): bool
    {
        return DB::table($table)
            ->where($foreignKey, $entityId)
            ->where('locale', $locale)
            ->whereRaw("`{$column}` LIKE BINARY ?", [$this->escapeLike($expected)])
            ->exists();
    }

    private function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $value);
    }

    private function reportSideNotes(
        ReconciliationReport $report,
        $legacyProducts,
        array $skipped,
        array $importedLegacyProductIds,
        array $ukProductTexts,
    ): void {
        $report->info('-- Окремо (не помилка) --');

        $zeroTariffEnabled = [];
        foreach ($legacyProducts as $row) {
            if (! $row->enabled) {
                continue;
            }
            $sum = (int) $row->price_next;
            for ($day = 1; $day <= 14; $day++) {
                $sum += (int) $row->{"price_{$day}"};
            }
            if ($sum === 0) {
                $zeroTariffEnabled[] = (int) $row->product_id;
            }
        }
        $publishedZeroTariff = 0;
        foreach ($legacyProducts as $row) {
            if (in_array((int) $row->product_id, $zeroTariffEnabled, true) && (int) $row->product_status === 1) {
                $publishedZeroTariff++;
            }
        }
        $report->info(sprintf(
            'увімкнені товари з повністю нульовим тарифом: %d (id: %s), з них опубліковано: %d',
            count($zeroTariffEnabled),
            implode(', ', $zeroTariffEnabled),
            $publishedZeroTariff,
        ));

        $withoutUk = 0;
        foreach ($importedLegacyProductIds as $productId) {
            if ($this->ukName($ukProductTexts, $productId) === null) {
                $withoutUk++;
            }
        }
        $report->info(sprintf('перенесені товари без українського перекладу: %d з %d', $withoutUk, count($importedLegacyProductIds)));

        $storeOnly = $this->legacy->storeOnlyProducts();
        $storeOnlyPublished = $storeOnly->filter(fn ($row) => (int) $row->status === 1)->count();
        $report->info(sprintf(
            'shop_product total=%d, без конфігурації прокату (залишки клону 2018)=%d, з них опубліковано=%d',
            $this->legacy->storeProductTotal(),
            $storeOnly->count(),
            $storeOnlyPublished,
        ));

        if ($skipped !== []) {
            $report->info(sprintf('пропущені товари (без категорії, не перенесені): %s', implode(', ', array_keys($skipped))));
        }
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
