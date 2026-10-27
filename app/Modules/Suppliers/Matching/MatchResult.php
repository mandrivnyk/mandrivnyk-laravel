<?php

namespace App\Modules\Suppliers\Matching;

use App\Modules\Suppliers\Enums\StockSyncItemStatus;

/**
 * P-488: one row's verdict. A matched row names the variant and its product; an ambiguous one names
 * NOTHING but how many candidates there were - the legacy did the same, and for the same reason: the
 * row goes into the report for a person to settle, not into the catalogue.
 */
class MatchResult
{
    public function __construct(
        public readonly StockSyncItemStatus $status,
        public readonly ?int $variantId = null,
        public readonly ?int $productId = null,
        public readonly int $candidates = 0,
    ) {}

    public function matched(): bool
    {
        return $this->status === StockSyncItemStatus::Matched;
    }
}
