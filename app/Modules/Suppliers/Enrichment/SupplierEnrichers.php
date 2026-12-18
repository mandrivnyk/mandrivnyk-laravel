<?php

namespace App\Modules\Suppliers\Enrichment;

use App\Modules\Suppliers\Models\StockSyncSupplier;

/**
 * P-682: the contract resolved per supplier, by the profile's `code`. Only Tramp has a driver; a supplier
 * without one gets null and its «Створити товар» works exactly as it did (P-667).
 */
class SupplierEnrichers
{
    /** @var array<string, class-string<SupplierEnricher>> */
    private const DRIVERS = [
        'tramp' => TrampEnricher::class,
    ];

    public static function for(StockSyncSupplier $supplier): ?SupplierEnricher
    {
        $class = self::DRIVERS[(string) $supplier->code] ?? null;

        return $class === null ? null : app($class);
    }
}
