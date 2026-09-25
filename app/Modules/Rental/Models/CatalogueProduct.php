<?php

namespace App\Modules\Rental\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use RuntimeException;

/**
 * docs/architecture/rental-schema.md, "Каталог".
 *
 * `slug` lives here rather than on the translation (ADR 0009: the address
 * is shared between locales). `store_product_id` has no FK constraint —
 * the Store module's products table does not exist in this codebase yet.
 *
 * `catalogue_category_id` (exposed as `canonicalCategory()`) is the category
 * used for URLs and breadcrumbs, not the only one a product belongs to
 * (ADR 0016). `categories()` is the full many-to-many set, and the invariant
 * that the canonical category must be among them is enforced unconditionally
 * in `booted()`. That puts an ordering requirement on every writer: attach
 * the category, then set the canonical. `CatalogueImporter` does exactly
 * that; see its `importProducts()`.
 *
 * `category()` is kept as an alias of `canonicalCategory()` for the
 * existing Filament admin (CatalogueProductResource) — P-05 forbids touching
 * Filament, so the older name stays live rather than being renamed away.
 */
#[Fillable([
    'catalogue_category_id', 'slug', 'article', 'status',
    'min_rental_days', 'max_quantity', 'servicing_days', 'deposit_amount',
    'price', 'used_price', 'store_product_id', 'legacy_id',
])]
class CatalogueProduct extends Model
{
    protected function casts(): array
    {
        return [
            'deposit_amount' => 'decimal:2',
            'price' => 'decimal:2',
            'used_price' => 'decimal:2',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (CatalogueProduct $product) {
            if ($product->catalogue_category_id === null || ! $product->exists) {
                // Nothing to police yet: a brand new row cannot have pivot
                // rows pointing at it (its id does not exist until this
                // save completes), so the only possible sequence is
                // create, then attach categories, then set the canonical.
                return;
            }

            $categories = $product->categories();

            if (! $categories->where('catalogue_categories.id', $product->catalogue_category_id)->exists()) {
                throw new RuntimeException(
                    "CatalogueProduct {$product->id}: canonical catalogue_category_id ({$product->catalogue_category_id}) ".
                    'must be among the product\'s categories() (ADR 0016).'
                );
            }
        });
    }

    /**
     * The canonical category: used for URLs and breadcrumbs. Must be one of
     * `categories()` when not null (ADR 0016, enforced in `booted()`).
     */
    public function canonicalCategory(): BelongsTo
    {
        return $this->belongsTo(CatalogueCategory::class, 'catalogue_category_id');
    }

    /**
     * Kept as an alias of `canonicalCategory()` — see the class docblock.
     */
    public function category(): BelongsTo
    {
        return $this->canonicalCategory();
    }

    /**
     * The full set of categories the product lies in, ordered by the
     * pivot's `sort` then by category id. `sort` belongs to the pair, not
     * to the product (docs/architecture/rental-schema.md).
     */
    public function categories(): BelongsToMany
    {
        return $this->belongsToMany(CatalogueCategory::class, 'catalogue_category_product', 'catalogue_product_id', 'catalogue_category_id')
            ->withPivot('sort')
            ->orderBy('catalogue_category_product.sort')
            ->orderBy('catalogue_categories.id');
    }

    public function translations(): HasMany
    {
        return $this->hasMany(CatalogueProductTranslation::class);
    }

    /**
     * The product's variants, ordered by `sort` (the storefront switcher
     * order) then by id — docs/architecture/rental-schema.md, "Варіанти
     * товару" (P-14, ADR 0021).
     */
    public function variants(): HasMany
    {
        return $this->hasMany(CatalogueProductVariant::class)
            ->orderBy('sort')
            ->orderBy('id');
    }

    public function tariff(): HasOne
    {
        return $this->hasOne(RentalTariff::class);
    }

    public function fleetUnits(): HasMany
    {
        return $this->hasMany(FleetUnit::class);
    }

    public function bookings(): HasMany
    {
        return $this->hasMany(RentalBooking::class);
    }

    public function occupancies(): HasMany
    {
        return $this->hasMany(Occupancy::class);
    }
}
