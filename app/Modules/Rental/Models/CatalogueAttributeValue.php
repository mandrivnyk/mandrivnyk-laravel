<?php

namespace App\Modules\Rental\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * docs/tasks/P-31-attribute-schema.md, docs/decisions/0022-product-attributes.md.
 *
 * One row per "product × characteristic × value" fact, mirroring legacy
 * `shop_product_features` — see the migration's docblock for the full
 * deviation-by-deviation accounting (real FKs everywhere, no `legacy_id`
 * here specifically). `variant()` is nullable: a value may belong to a
 * specific variant rather than the product as a whole (159 of 2 834
 * rental links, `docs/migration/09-product-features.md` section 1).
 *
 * Multi-valued characteristics (`is_multiple`) are simply several rows
 * sharing `product_id`/`attribute_id` — this model and its table place no
 * additional constraint against that ("Багатозначність — завжди, а не за
 * прапорцем").
 */
#[Fillable([
    'catalogue_product_id', 'catalogue_attribute_id', 'catalogue_attribute_value_option_id',
    'catalogue_product_variant_id', 'sort',
])]
class CatalogueAttributeValue extends Model
{
    public $timestamps = false;

    public function product(): BelongsTo
    {
        return $this->belongsTo(CatalogueProduct::class, 'catalogue_product_id');
    }

    public function attribute(): BelongsTo
    {
        return $this->belongsTo(CatalogueAttribute::class, 'catalogue_attribute_id');
    }

    public function option(): BelongsTo
    {
        return $this->belongsTo(CatalogueAttributeValueOption::class, 'catalogue_attribute_value_option_id');
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(CatalogueProductVariant::class, 'catalogue_product_variant_id');
    }
}
