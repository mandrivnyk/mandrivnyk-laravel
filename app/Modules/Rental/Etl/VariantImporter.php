<?php

namespace App\Modules\Rental\Etl;

use App\Modules\Rental\Enums\VariantCondition;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\CatalogueVariantStock;
use App\Modules\Rental\Models\CatalogueVariantSupplierStock;
use App\Modules\Rental\Models\CatalogueVariantTranslation;
use App\Modules\Rental\Models\Location;
use App\Modules\Suppliers\Models\Supplier;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * `rental:catalogue:variants:import` — docs/tasks/E-06-product-variants-etl.md.
 *
 * Idempotent the same way `CatalogueImporter` is: every write is an
 * `updateOrCreate` keyed by `legacy_id` (variants, suppliers) or by the
 * unique pair the schema already enforces (translations: `(variant_id,
 * locale)`; own stock: `(variant_id, location_id)`; supplier stock:
 * `(variant_id, supplier_id)`). Own/supplier stock carry no `legacy_id` at
 * all (P-14 decided that; see those tables' migrations) — a run always
 * recomputes the same classification from the same legacy rows, so
 * `updateOrCreate` on the natural key is sufficient, same reasoning as
 * `CatalogueImporter`'s pivot `sync()`.
 *
 * Runs after `rental:catalogue:import`: it resolves each variant's
 * `catalogue_product_id` by looking up `CatalogueProduct.legacy_id`, and
 * each stock row's location by `locations.code` (`shop`, `storage` —
 * `storage` is expected to already exist, seeded by `LocationSeeder`, not
 * created here — CLAUDE.md: locations are reference data the ETL does not
 * own).
 */
class VariantImporter
{
    public function __construct(private readonly LegacyVariantSource $legacy) {}

    public function import(): VariantImportSummary
    {
        $summary = new VariantImportSummary;

        DB::transaction(function () use ($summary) {
            $supplierIdMap = $this->importSuppliers($summary);
            $variantIdMap = $this->importVariants($summary);
            $this->importStocks($summary, $variantIdMap, $supplierIdMap);
        });

        return $summary;
    }

    /**
     * @return array<int, int> legacy shop_stocksync_supplier.id => suppliers.id
     */
    private function importSuppliers(VariantImportSummary $summary): array
    {
        $map = [];

        foreach ($this->legacy->suppliers() as $row) {
            $supplier = Supplier::updateOrCreate(
                ['legacy_id' => (int) $row->id],
                [
                    'code' => $row->code,
                    'name' => $row->name,
                    'is_active' => (bool) $row->enabled,
                ],
            );
            $map[(int) $row->id] = $supplier->id;
            $summary->suppliersImported++;
        }

        return $map;
    }

    /**
     * @return array<int, int> legacy shop_product_skus.id => catalogue_product_variants.id
     */
    private function importVariants(VariantImportSummary $summary): array
    {
        $ukNames = $this->legacy->variantUkNames();
        $productIdByLegacyId = CatalogueProduct::whereNotNull('legacy_id')->pluck('id', 'legacy_id');

        $variantIdMap = [];

        foreach ($this->legacy->variants() as $row) {
            $productId = $productIdByLegacyId[(int) $row->product_id] ?? null;
            if ($productId === null) {
                // Every row here comes from a join against shop_prokat, so
                // this should not happen given today's data; guarded
                // rather than assumed, so a legacy/app drift fails loudly
                // instead of orphaning a variant.
                throw new RuntimeException(
                    "VariantImporter: shop_product_skus.id={$row->id} belongs to legacy product ".
                    "{$row->product_id}, which has no catalogue_products row. Run rental:catalogue:import first."
                );
            }

            $condition = LegacyUsedPricePolicy::matchesUsedLabel($row->name, $row->sku)
                ? VariantCondition::Used
                : VariantCondition::New;

            $variant = CatalogueProductVariant::updateOrCreate(
                ['legacy_id' => (int) $row->id],
                [
                    'catalogue_product_id' => $productId,
                    'condition' => $condition,
                    'article' => $this->blankToNull($row->sku),
                    'barcode' => $this->blankToNull($row->scanbarcode_barcode),
                    'price' => (float) $row->price > 0 ? $row->price : null,
                    'is_available' => (bool) $row->available,
                    'sort' => (int) $row->sort,
                ],
            );
            $variantIdMap[(int) $row->id] = $variant->id;
            $summary->variantsImported++;

            // ru: always, straight from shop_product_skus.name — no
            // fallback, same as the uk rule below has none (E-06: "якщо
            // української немає — рядка з locale='uk' просто не створюй,
            // як і для товарів").
            CatalogueVariantTranslation::updateOrCreate(
                ['catalogue_product_variant_id' => $variant->id, 'locale' => 'ru'],
                ['name' => (string) $row->name],
            );
            $summary->variantTranslationsRu++;

            $ukName = $ukNames[(int) $row->id] ?? null;
            if ($ukName !== null) {
                CatalogueVariantTranslation::updateOrCreate(
                    ['catalogue_product_variant_id' => $variant->id, 'locale' => 'uk'],
                    ['name' => $ukName],
                );
                $summary->variantTranslationsUk++;
            }
        }

        return $variantIdMap;
    }

    /**
     * @param  array<int, int>  $variantIdMap  legacy shop_product_skus.id => catalogue_product_variants.id
     * @param  array<int, int>  $supplierIdMap  legacy shop_stocksync_supplier.id => suppliers.id
     */
    private function importStocks(VariantImportSummary $summary, array $variantIdMap, array $supplierIdMap): void
    {
        $shopLocationId = Location::where('code', 'shop')->value('id');
        $storageLocationId = Location::where('code', 'storage')->value('id');

        if ($shopLocationId === null || $storageLocationId === null) {
            throw new RuntimeException(
                'VariantImporter: locations "shop" and "storage" must both exist before importing stock. '.
                'Run `php artisan db:seed --class=LocationSeeder` first.'
            );
        }

        // Our own stock at "В магазине" (shop_stock.id = 1) — clean, never
        // touched by a supplier price-sync run (E-06, "Постачальники й
        // запас").
        foreach ($this->legacy->shopStockRows() as $row) {
            if ((int) $row->count === 0) {
                continue;
            }

            $variantId = $variantIdMap[(int) $row->sku_id] ?? null;
            if ($variantId === null) {
                continue;
            }

            CatalogueVariantStock::updateOrCreate(
                ['catalogue_product_variant_id' => $variantId, 'location_id' => $shopLocationId],
                ['quantity' => (int) $row->count],
            );
            $summary->ownStockRowsImported++;
        }

        // "Склад" (shop_stock.id = 2) is mixed: a row whose sku_id was ever
        // matched by a price-sync run belongs to that run's supplier (most
        // recent one); a row that was never touched by any run is ours,
        // filed under the "storage" location — same split rule as
        // docs/architecture/rental-schema.md, "Що з цього переносимо з
        // легасі".
        $supplierBySku = $this->legacy->warehouseSupplierBySku();

        foreach ($this->legacy->warehouseStockRows() as $row) {
            if ((int) $row->count === 0) {
                continue;
            }

            $variantId = $variantIdMap[(int) $row->sku_id] ?? null;
            if ($variantId === null) {
                continue;
            }

            $supplierLegacyId = $supplierBySku[(int) $row->sku_id] ?? null;

            if ($supplierLegacyId !== null) {
                $supplierId = $supplierIdMap[$supplierLegacyId] ?? null;
                if ($supplierId === null) {
                    // A sku_id was matched by a supplier run whose
                    // shop_stocksync_supplier row is not among suppliers()
                    // — should not happen (both come from the same legacy
                    // database), guarded rather than assumed.
                    throw new RuntimeException(
                        "VariantImporter: shop_stocksync_item points at supplier legacy_id={$supplierLegacyId}, ".
                        'which has no matching shop_stocksync_supplier row.'
                    );
                }

                CatalogueVariantSupplierStock::updateOrCreate(
                    ['catalogue_product_variant_id' => $variantId, 'supplier_id' => $supplierId],
                    ['quantity' => (int) $row->count],
                );
                $summary->supplierStockRowsImported++;
            } else {
                CatalogueVariantStock::updateOrCreate(
                    ['catalogue_product_variant_id' => $variantId, 'location_id' => $storageLocationId],
                    ['quantity' => (int) $row->count],
                );
                $summary->ownStockRowsImported++;
            }
        }
    }

    private function blankToNull(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }
}
