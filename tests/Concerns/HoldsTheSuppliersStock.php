<?php

namespace Tests\Concerns;

use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Suppliers\Models\Supplier;
use Illuminate\Support\Facades\DB;

/**
 * P-526: since the supplier's number lives in `catalogue_variant_supplier_stocks`, a fixture that says
 * «this variant holds 3» must say WHOSE 3. A bare `stock` is the shop's own part - that is exactly the
 * thing the card protects - so the older fixtures, which meant «the supplier's three», get the row here.
 */
trait HoldsTheSuppliersStock
{
    protected function supplierRow(CatalogueProductVariant $variant, int $quantity, string $code = 'terra'): void
    {
        $supplier = Supplier::firstOrCreate(['code' => $code], ['name' => $code, 'is_active' => true]);
        DB::table('catalogue_variant_supplier_stocks')->updateOrInsert(
            ['catalogue_product_variant_id' => $variant->id, 'supplier_id' => $supplier->id],
            ['quantity' => $quantity, 'created_at' => now(), 'updated_at' => now()],
        );
    }

    /** @return array{0: int, 1: ?int} the total on the variant and the supplier's row */
    protected function totalAndRow(CatalogueProductVariant $variant, string $code = 'terra'): array
    {
        $row = DB::table('catalogue_variant_supplier_stocks as s')->join('suppliers as p', 'p.id', '=', 's.supplier_id')
            ->where('s.catalogue_product_variant_id', $variant->id)->where('p.code', $code)->value('s.quantity');

        return [(int) $variant->fresh()->stock, $row === null ? null : (int) $row];
    }
}
