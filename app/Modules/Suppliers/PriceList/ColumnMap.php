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

    /**
     * @param  array<string, int|null>  $columns
     * @param  list<string>  $stockMarkers  P-661: the phrases that mean «there is», folded for comparison
     */
    private function __construct(
        public readonly array $columns,
        public readonly StockSyncMatchKey $match,
        public readonly StockSyncMatchTarget $matchTarget,
        public readonly StockSyncQuantity $quantityMode,
        public readonly StockSyncRound $roundMode,
        public readonly int $roundStep,
        public readonly array $stockMarkers = [],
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

        // P-661, the same self-defence and a worse danger than column 0: the phrase mode counts as «none»
        // everything that is not a marker, so a profile in that mode with NO markers named would read the
        // whole file as nought - and with «оновлювати наявність» on, that zeroes a supplier's whole range
        // in one run. Nothing to compare with means the flag mode, which is what such a column read as
        // before this card: wrong about the second phrase, but wrong without emptying the catalogue.
        $markers = self::markers($raw['stock_markers'] ?? null);
        if ($quantity === StockSyncQuantity::Marker && $markers === []) {
            $quantity = StockSyncQuantity::Flag;
        }

        return new self(
            columns: $columns,
            match: StockSyncMatchKey::tryFrom((string) ($raw['match'] ?? '')) ?? StockSyncMatchKey::Barcode,
            matchTarget: StockSyncMatchTarget::tryFrom((string) ($raw['match_target'] ?? '')) ?? StockSyncMatchTarget::ScanBarcode,
            quantityMode: $quantity,
            roundMode: StockSyncRound::tryFrom((string) ($raw['price_round_mode'] ?? '')) ?? StockSyncRound::File,
            roundStep: max(1, (int) ($raw['price_round_step'] ?? 1)),
            stockMarkers: $markers,
        );
    }

    /**
     * P-661: the phrases of the `marker` mode, as the profile holds them - one string the admin typed,
     * or a list from hand-written JSON. A line, a semicolon and a comma all separate: a marker of
     * availability is «В наявності», not a sentence with punctuation in it, and a person who types two
     * phrases on one line means two phrases.
     *
     * They come back FOLDED - trimmed, lower-cased, inner runs of space (the no-break one included,
     * which Excel hands out freely) squeezed to one - because that is the only form in which they are
     * ever used: {@see PriceRows::quantity()} folds the cell the same way and compares the two.
     *
     * @return list<string>
     */
    public static function markers(mixed $raw): array
    {
        $pieces = is_array($raw)
            ? array_map(fn (mixed $one): string => is_scalar($one) ? (string) $one : '', $raw)
            : (preg_split('~[\r\n;,]+~u', (string) $raw) ?: []);

        $folded = [];
        foreach ($pieces as $piece) {
            $one = self::fold($piece);
            if ($one !== '' && ! in_array($one, $folded, true)) {
                $folded[] = $one;
            }
        }

        return $folded;
    }

    /** One spelling of one phrase: the form in which a marker and a cell may be compared at all. */
    public static function fold(string $value): string
    {
        $value = str_replace(["\xc2\xa0", "\xe2\x80\xaf"], ' ', $value);

        return (string) preg_replace('~\s+~u', ' ', trim(mb_strtolower($value)));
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
