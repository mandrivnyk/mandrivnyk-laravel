<?php

namespace App\Modules\Suppliers\Matching;

use App\Modules\Suppliers\Enums\StockSyncItemStatus;
use App\Modules\Suppliers\Sync\PreviewRun;

/**
 * P-488: one row's verdict. A matched row names the variant and its product; an ambiguous one picks NO
 * single variant - the matcher is right about that. P-525: it still carries the variants that share the
 * key, because the legacy's runner does not leave the row alone: the supplier described all of them
 * with one line, so `sharedIdentifierPlan` updates every one of them (see {@see PreviewRun}).
 */
class MatchResult
{
    public function __construct(
        public readonly StockSyncItemStatus $status,
        public readonly ?int $variantId = null,
        public readonly ?int $productId = null,
        public readonly int $candidates = 0,
        /** @var list<array{id: int, product_id: int}> P-525: an ambiguous row's variants - the ones a shared key updates ALL of */
        public readonly array $variants = [],
    ) {}

    public function matched(): bool
    {
        return $this->status === StockSyncItemStatus::Matched;
    }
}
