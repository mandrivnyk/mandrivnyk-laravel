<?php

namespace App\Modules\Rental\Catalogue;

use App\Modules\Rental\Models\CatalogueProduct;

/**
 * Outcome of `CategoryMembership::remove()` (P-09, "Прибрати з цієї
 * категорії"). `$skipped` carries the full models, not just ids or names —
 * the card requires the products to be named in the notification, and
 * naming a product means resolving its translation, which is the page's
 * job, not this service's.
 *
 * docs/tasks/P-11-catalogue-polish.md item 3: `$notBelonging` is the third
 * bucket — products with no pivot row for the exact category being removed
 * from (reachable when the calling screen widened the list by "включно з
 * підкатегоріями" and a selected row actually belongs to a descendant, not
 * this category). Previously this fell through `remove()` uncounted; the
 * card asks only for a count in the notification, but the full models are
 * kept here for symmetry with `$skipped` and in case a future caller needs
 * to name them too.
 */
final class RemoveFromCategoryResult
{
    /**
     * @param  list<CatalogueProduct>  $skipped  products whose canonical
     *                                           category is the one being
     *                                           removed from (ADR 0016) —
     *                                           left untouched on purpose.
     * @param  list<CatalogueProduct>  $notBelonging  products with no pivot
     *                                                row for this exact
     *                                                category — `detach()`
     *                                                affected zero rows.
     */
    public function __construct(
        public readonly int $removed,
        public readonly array $skipped,
        public readonly array $notBelonging = [],
    ) {}

    public function skippedCount(): int
    {
        return count($this->skipped);
    }

    public function notBelongingCount(): int
    {
        return count($this->notBelonging);
    }
}
