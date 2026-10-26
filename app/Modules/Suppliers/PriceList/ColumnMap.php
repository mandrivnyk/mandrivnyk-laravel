<?php

namespace App\Modules\Suppliers\PriceList;

use App\Modules\Suppliers\Enums\StockSyncMatchKey;
use App\Modules\Suppliers\Enums\StockSyncMatchTarget;
use App\Modules\Suppliers\Enums\StockSyncQuantity;
use App\Modules\Suppliers\Enums\StockSyncRound;

/**
 * P-486: the supplier profile's column layout, carried over from `defaultColumnMap()` and
 * `sanitizeColumnMap()` of `shopStocksyncSupplierPolicy`. Nine columns, and every one of them may be
 * written as a NUMBER or as a LETTER - because suppliers send both and the admin types what they see
 * in Excel ({@see XlsxFile::normalizeColumn()} takes `3`, `'3'` and `'D'` for the same column).
 *
 * A column that is not named is `null`, and a null column reads as ''. That is the legacy's behaviour
 * and it matters: a price list without a brand column is not a broken price list.
 */
class ColumnMap
{
    /** The nine columns, in the legacy's own order; the labels live in the admin, not here. */
    public const FIELDS = ['barcode', 'vendor_code', 'name', 'brand', 'color', 'size', 'price', 'price_opt', 'quantity'];

    /** @param  array<string, int|null>  $columns */
    private function __construct(
        public readonly array $columns,
        public readonly StockSyncMatchKey $match,
        public readonly StockSyncMatchTarget $matchTarget,
        public readonly StockSyncQuantity $quantityMode,
        public readonly StockSyncRound $roundMode,
        public readonly int $roundStep,
    ) {}

    /** @param  array<string, mixed>|string|null  $raw  the profile's `column_map` as stored (JSON or array) */
    public static function of(array|string|null $raw): self
    {
        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
            $raw = is_array($decoded) ? $decoded : [];
        }
        $raw ??= [];

        $columns = [];
        foreach (self::FIELDS as $field) {
            $columns[$field] = array_key_exists($field, $raw) ? XlsxFile::normalizeColumn($raw[$field]) : null;
        }

        $quantity = StockSyncQuantity::tryFrom((string) ($raw['quantity_mode'] ?? '')) ?? StockSyncQuantity::Number;
        // Nothing to count a number from: the legacy turns such a profile into the constant mode rather
        // than reading column 0 by accident.
        if ($columns['quantity'] === null && $quantity !== StockSyncQuantity::Constant) {
            $quantity = StockSyncQuantity::Constant;
        }

        return new self(
            columns: $columns,
            match: StockSyncMatchKey::tryFrom((string) ($raw['match'] ?? '')) ?? StockSyncMatchKey::Barcode,
            matchTarget: StockSyncMatchTarget::tryFrom((string) ($raw['match_target'] ?? '')) ?? StockSyncMatchTarget::ScanBarcode,
            quantityMode: $quantity,
            roundMode: StockSyncRound::tryFrom((string) ($raw['price_round_mode'] ?? '')) ?? StockSyncRound::File,
            roundStep: max(1, (int) ($raw['price_round_step'] ?? 1)),
        );
    }

    public function column(string $field): ?int
    {
        return $this->columns[$field] ?? null;
    }

    /** The column the row's key is read from: the one the profile matches BY, barcode or vendor code. */
    public function keyColumn(): ?int
    {
        return $this->column($this->match->value);
    }
}
