<?php

namespace App\Modules\Rental\Models;

use App\Modules\Rental\Enums\AttributeStatus;
use App\Modules\Rental\Enums\AttributeValueType;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * docs/tasks/P-31-attribute-schema.md, docs/decisions/0022-product-attributes.md.
 *
 * ADR 0022, "Однойменні характеристики не зливаються": rows with the same
 * `name` (in translations) are deliberately distinct rows here — `code` is
 * the only uniqueness this table enforces. `Материал` of a backpack and
 * `Материал` of a burner are two different rows with two different
 * `valueOptions()` dictionaries; nothing in this model collapses them.
 *
 * `unit` is the **canonical** unit for this characteristic (deviation 8,
 * see the migration's docblock) — distinct from
 * `CatalogueAttributeValueOption::unit`, which is the unit an individual
 * value was entered in.
 */
#[Fillable([
    'code', 'value_type', 'unit', 'is_selectable', 'is_multiple', 'status',
    'sort', 'parent_id', 'component_index', 'legacy_id',
])]
class CatalogueAttribute extends Model
{
    protected function casts(): array
    {
        return [
            'value_type' => AttributeValueType::class,
            'status' => AttributeStatus::class,
            'is_selectable' => 'boolean',
            'is_multiple' => 'boolean',
        ];
    }

    /**
     * The composite this characteristic is a component of (e.g. a
     * `Габаритные размеры.N` row's parent), or null. See the migration's
     * docblock: population is an ETL concern, this only models the shape.
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    /**
     * A container's components in order (`.0`, `.1`, `.2`): the numbers of
     * one measurement. Empty for anything that is not a container.
     */
    public function components(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id')->orderBy('component_index');
    }

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    public function translations(): HasMany
    {
        return $this->hasMany(CatalogueAttributeTranslation::class);
    }

    /**
     * This characteristic's own value dictionary, ordered by `sort` then by
     * id — deviation 2's single replacement for legacy's seven
     * `shop_feature_values_*` tables. For a `boolean` characteristic this
     * is where the two "Так"/"Ні" rows (deviation 3) live once the ETL adds
     * them; this schema does not seed them.
     */
    public function valueOptions(): HasMany
    {
        return $this->hasMany(CatalogueAttributeValueOption::class)
            ->orderBy('sort')
            ->orderBy('id');
    }

    /**
     * Every product type this characteristic serves — many-to-many, per
     * ADR 0022 (`Вес` serves 19 of the 40 rental types).
     */
    public function types(): BelongsToMany
    {
        return $this->belongsToMany(CatalogueProductType::class, 'catalogue_type_attribute', 'catalogue_attribute_id', 'catalogue_product_type_id')
            ->withPivot('sort');
    }

    public function values(): HasMany
    {
        return $this->hasMany(CatalogueAttributeValue::class);
    }
}
