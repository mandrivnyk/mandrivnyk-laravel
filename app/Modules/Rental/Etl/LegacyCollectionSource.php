<?php

namespace App\Modules\Rental\Etl;

use Illuminate\Support\Collection;

/**
 * What `CollectionImporter` and `CollectionReconciler` need from legacy `prokat` — P-309.
 * Real implementation: `LegacyCollectionRepository`; fixture: `Tests\Support\Rental\FakeLegacyCollectionSource`.
 */
interface LegacyCollectionSource
{
    /** @return Collection<int, object> shop_set: id (string), name, type, rule, sort, create_datetime, edit_datetime, count */
    public function sets(): Collection;

    /** @return Collection<int, object> shop_set_products: set_id (string, may be ''), product_id, sort */
    public function setProducts(): Collection;

    /** @return Collection<int, object> shop_product_related: product_id, type, related_product_id */
    public function related(): Collection;

    /** @return Collection<int, object> shop_product ids that exist in legacy: id, status */
    public function products(): Collection;
}
