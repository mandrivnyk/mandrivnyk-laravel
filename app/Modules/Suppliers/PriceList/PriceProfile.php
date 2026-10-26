<?php

namespace App\Modules\Suppliers\PriceList;

use App\Modules\Suppliers\Models\StockSyncSupplier;

/**
 * P-486: everything the READING needs from a supplier profile, and nothing else. The profile row
 * (P-485) also carries where to fetch the file, which credentials to use and what to update - none of
 * that reaches here, so reading a price list needs no source, no password and no catalogue.
 *
 * It exists so the readers can be tested without a database: a profile is six plain values.
 */
class PriceProfile
{
    public function __construct(
        public readonly ColumnMap $columns,
        public readonly int $sheetIndex = 0,
        public readonly int $skipRows = 0,
        public readonly float $priceMultiplier = 1.0,
        public readonly int $priceRound = 0,
        public readonly int $defaultQuantity = 0,
    ) {}

    public static function of(StockSyncSupplier $supplier): self
    {
        return new self(
            columns: ColumnMap::of($supplier->column_map),
            sheetIndex: max(0, (int) $supplier->sheet_index),
            skipRows: max(0, (int) $supplier->skip_rows),
            priceMultiplier: (float) $supplier->price_multiplier > 0 ? (float) $supplier->price_multiplier : 1.0,
            priceRound: max(0, (int) $supplier->price_round),
            defaultQuantity: max(0, (int) $supplier->default_quantity),
        );
    }

    /** @param  array<string, mixed>  $raw */
    public static function fromArray(array $raw): self
    {
        return new self(
            columns: ColumnMap::of($raw['column_map'] ?? []),
            sheetIndex: max(0, (int) ($raw['sheet_index'] ?? 0)),
            skipRows: max(0, (int) ($raw['skip_rows'] ?? 0)),
            priceMultiplier: (float) ($raw['price_multiplier'] ?? 1) > 0 ? (float) ($raw['price_multiplier'] ?? 1) : 1.0,
            priceRound: max(0, (int) ($raw['price_round'] ?? 0)),
            defaultQuantity: max(0, (int) ($raw['default_quantity'] ?? 0)),
        );
    }
}
