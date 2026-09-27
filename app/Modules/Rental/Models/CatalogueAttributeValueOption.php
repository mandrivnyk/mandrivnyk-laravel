<?php

namespace App\Modules\Rental\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * docs/tasks/P-31-attribute-schema.md, docs/decisions/0022-product-attributes.md.
 *
 * One dictionary, scoped to its `attribute()` — `UNIQUE (catalogue_attribute_id,
 * value)`, the same mechanism ADR 0022 credits with keeping `Cordura` and
 * `сталь` in separate domains rather than one merged list (deviation 2's
 * replacement for legacy's seven `shop_feature_values_*` tables).
 *
 * `unit` here is the unit **as entered** for this value; the
 * characteristic's own canonical unit is `CatalogueAttribute::unit`
 * (deviation 8).
 *
 * For a `boolean` characteristic, the two rows here ("Так" / "Ні") are what
 * deviation 3 replaces legacy's `feature_value_id = 0|1` with — this model
 * does not create them; that is the ETL card that follows P-31.
 */
#[Fillable([
    'catalogue_attribute_id', 'value', 'value_numeric', 'unit', 'color_code', 'sort', 'legacy_id',
])]
class CatalogueAttributeValueOption extends Model
{
    protected function casts(): array
    {
        return [
            'value_numeric' => 'float',
        ];
    }

    public function attribute(): BelongsTo
    {
        return $this->belongsTo(CatalogueAttribute::class, 'catalogue_attribute_id');
    }

    public function translations(): HasMany
    {
        return $this->hasMany(CatalogueAttributeValueOptionTranslation::class);
    }

    public function values(): HasMany
    {
        return $this->hasMany(CatalogueAttributeValue::class, 'catalogue_attribute_value_option_id');
    }
}
