<?php

namespace App\Modules\Rental\Models;

use App\Modules\Rental\Enums\VariantCondition;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * docs/architecture/rental-schema.md, "Варіанти товару" (P-14, ADR 0021).
 *
 * A product's variants: exactly one is normally `used` and that is the one
 * rented out (the rest are `new`) — but the schema does not forbid several
 * (measured 2026-09-24: two-to-four `used` variants in 13 of 183 products).
 * `article` and `barcode` are both optional and independent identifiers.
 */
#[Fillable([
    'catalogue_product_id', 'condition', 'article', 'barcode',
    'price', 'is_available', 'stock', 'sort', 'legacy_id',
])]
class CatalogueProductVariant extends Model
{
    protected function casts(): array
    {
        return [
            'condition' => VariantCondition::class,
            'price' => 'decimal:2',
            'is_available' => 'boolean',
            'stock' => 'integer',
        ];
    }

    /**
     * P-64: a variant with no `legacy_id` was created by a person, not by
     * the ETL — the only kind the admin lets anyone edit or delete. An
     * imported one is overwritten by the next `rental:catalogue:variants:
     * import` run (an idempotent upsert keyed by `legacy_id`), so editing it
     * would promise something the system does not keep.
     */
    public function isManual(): bool
    {
        return $this->legacy_id === null;
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(CatalogueProduct::class, 'catalogue_product_id');
    }

    public function translations(): HasMany
    {
        return $this->hasMany(CatalogueVariantTranslation::class);
    }

    public function stocks(): HasMany
    {
        return $this->hasMany(CatalogueVariantStock::class);
    }

    public function supplierStocks(): HasMany
    {
        return $this->hasMany(CatalogueVariantSupplierStock::class);
    }

    /**
     * docs/tasks/P-31-attribute-schema.md: attribute values scoped to this
     * specific variant rather than the product as a whole (nullable
     * `catalogue_attribute_values.catalogue_product_variant_id`).
     */
    public function attributeValues(): HasMany
    {
        return $this->hasMany(CatalogueAttributeValue::class, 'catalogue_product_variant_id');
    }

    /**
     * The variant's **own** picks from the product's gallery, ordered by
     * the pivot's `sort` then by image id — may be empty even when the
     * product has photos (docs/architecture/rental-schema.md, "Зображення
     * товарів і варіантів", P-16). Read this when you specifically need to
     * know what the variant itself selected (e.g. an admin picker); for
     * anything that renders a variant's photos, use `displayImages()`
     * instead, which is what actually appears on the storefront.
     */
    public function images(): BelongsToMany
    {
        return $this->belongsToMany(CatalogueImage::class, 'catalogue_variant_image', 'catalogue_product_variant_id', 'catalogue_image_id')
            ->withPivot('sort')
            ->orderBy('catalogue_variant_image.sort')
            ->orderBy('catalogue_images.id');
    }

    /**
     * What the storefront actually shows for this variant: its own
     * `images()` when it picked any, otherwise the product's full gallery
     * — a variant with no picks of its own is never empty-handed
     * (docs/architecture/rental-schema.md: "Варіант без зв'язків показує
     * галерею товару, а не порожнечу"). Not a relation (the fallback can't
     * be expressed as one query), so eager-load both `images` and
     * `product.images` before calling this on more than one variant, or it
     * issues queries per row.
     */
    public function displayImages(): Collection
    {
        $own = $this->images;

        return $own->isNotEmpty() ? $own : $this->product->images;
    }
}
