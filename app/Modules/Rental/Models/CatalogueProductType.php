<?php

namespace App\Modules\Rental\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * docs/tasks/P-31-attribute-schema.md, docs/decisions/0022-product-attributes.md.
 *
 * The axis a product's set of characteristics is drawn from — "Вісь
 * організації в Webasyst — тип товару, а не категорія" (ADR 0022). A
 * product belongs to at most one type (`CatalogueProduct::type()`,
 * nullable); a type serves many characteristics and vice versa
 * (`attributes()`, via `catalogue_type_attribute`).
 */
#[Fillable(['code', 'icon', 'sort', 'legacy_id'])]
class CatalogueProductType extends Model
{
    public function translations(): HasMany
    {
        return $this->hasMany(CatalogueProductTypeTranslation::class);
    }

    public function products(): HasMany
    {
        return $this->hasMany(CatalogueProduct::class);
    }

    /**
     * The characteristics available on this type's product form, ordered
     * by the pivot's own `sort` then by attribute id — a type's field order
     * belongs to the pair, not to the characteristic (ADR 0022: "одна
     * характеристика може обслуговувати кілька типів, як `Вес` обслуговує
     * девʼятнадцять" — each of those nineteen may order it differently).
     */
    public function attributes(): BelongsToMany
    {
        return $this->belongsToMany(CatalogueAttribute::class, 'catalogue_type_attribute', 'catalogue_product_type_id', 'catalogue_attribute_id')
            ->withPivot('sort')
            ->orderBy('catalogue_type_attribute.sort')
            ->orderBy('catalogue_attributes.id');
    }
}
