<?php

namespace App\Modules\Rental\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** docs/tasks/P-309-collections-and-related-products.md. Membership of a product in a collection. */
#[Fillable(['catalogue_collection_id', 'catalogue_product_id', 'sort', 'legacy_id'])]
class CatalogueCollectionProduct extends Model
{
    public function product(): BelongsTo
    {
        return $this->belongsTo(CatalogueProduct::class, 'catalogue_product_id');
    }
}
