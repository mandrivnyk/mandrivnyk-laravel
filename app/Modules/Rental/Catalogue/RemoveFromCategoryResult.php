<?php

namespace App\Modules\Rental\Catalogue;

use App\Modules\Rental\Models\RentalProduct;

/**
 * Outcome of `CategoryMembership::remove()` (P-09, "Прибрати з цієї
 * категорії"). `$skipped` carries the full models, not just ids or names —
 * the card requires the products to be named in the notification, and
 * naming a product means resolving its translation, which is the page's
 * job, not this service's.
 */
final class RemoveFromCategoryResult
{
    /**
     * @param  list<RentalProduct>  $skipped  products whose canonical
     *                                        category is the one being
     *                                        removed from (ADR 0016) —
     *                                        left untouched on purpose.
     */
    public function __construct(
        public readonly int $removed,
        public readonly array $skipped,
    ) {}

    public function skippedCount(): int
    {
        return count($this->skipped);
    }
}
