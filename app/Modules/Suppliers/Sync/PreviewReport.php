<?php

namespace App\Modules\Suppliers\Sync;

/**
 * P-489: what a dry run saw. Everything in it is a DIFFERENCE, not a new value - «було 3, стане 0»,
 * «було 1 200, стане 1 320» - because the card says a report of new values does not read.
 *
 * `runId` is null when the run was asked not to leave a trace (`--no-save`): that is the only way to
 * look at a price list against the development catalogue, where nothing may be written at all.
 */
class PreviewReport
{
    /**
     * @param  array{rows_total: int, rows_valid: int, rows_matched: int, rows_unmatched: int, rows_ambiguous: int, skus_stock: int, skus_price: int, skus_used: int, skus_zeroed: int}  $counters
     * @param  list<array<string, mixed>>  $rows
     * @param  list<array{variant_id: int, product_id: int, vendor_code: string, name: string, stock_from: ?int, stock_to: ?int, supplier_from: ?int, supplier_changes: bool}>  $zeroed
     */
    public function __construct(
        public readonly string $supplierCode,
        public readonly string $fileName,
        public readonly array $counters,
        public readonly array $rows,
        public readonly array $zeroed,
        public readonly ?int $runId = null,
    ) {}

    /** @return list<array<string, mixed>> */
    public function of(string $status): array
    {
        return array_values(array_filter($this->rows, fn (array $row): bool => $row['status'] === $status));
    }

    /** @return list<array<string, mixed>> the rows that would really change something */
    public function changing(): array
    {
        return array_values(array_filter($this->rows, fn (array $row): bool => $row['changes'] !== []));
    }

    /**
     * P-525: the variants a shared key reaches, one entry per variant, each with the row it came from.
     *
     * @return list<array{row: array<string, mixed>, variant_id: int, product_id: int, changes: array<string, mixed>}>
     */
    public function sharedTargets(): array
    {
        $out = [];
        foreach ($this->rows as $row) {
            foreach ($row['shared'] ?? [] as $target) {
                $out[] = array_merge($target, ['row' => $row]);
            }
        }

        return $out;
    }
}
