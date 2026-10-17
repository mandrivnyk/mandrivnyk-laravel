<?php

namespace App\Modules\Rental\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * docs/tasks/P-309-collections-and-related-products.md. A DIRECTED link: product -> related.
 * `kind` is `cross` (legacy cross_selling) or `up` (legacy upselling). The reverse is never implied.
 */
#[Fillable(['catalogue_product_id', 'related_product_id', 'kind', 'legacy_id'])]
class CatalogueProductRelation extends Model
{
    public const KINDS = ['cross_selling' => 'cross', 'upselling' => 'up'];
}
