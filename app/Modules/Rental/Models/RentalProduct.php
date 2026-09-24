<?php

namespace App\Modules\Rental\Models;

use App\Modules\Rental\Enums\ProductCondition;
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
 * `rental_category_id` (exposed as `canonicalCategory()`) is the category
 * used for URLs and breadcrumbs, not the only one a product belongs to
 * (ADR 0016). `categories()` is the full many-to-many set; the invariant
 * that the canonical category must be among them is enforced in `booted()`
 * — but only once the product has at least one category link. Every
 * product ETL has imported so far has a canonical id and an empty pivot
 * (populating it is E-03's job, out of P-05's scope); policing the
 * invariant unconditionally would reject every one of them on their next
 * `updateOrCreate`. See the P-05 port report for this trade-off.
 *
 * `category()` is kept as an alias of `canonicalCategory()` for the
 * existing Filament admin (RentalProductResource) — P-05 forbids touching
 * Filament, so the older name stays live rather than being renamed away.
 */
#[Fillable([
    'rental_category_id', 'slug', 'article', 'status', 'condition',
    'min_rental_days', 'max_quantity', 'servicing_days', 'deposit_amount',
    'price', 'used_price', 'store_product_id', 'legacy_id',
])]
class RentalProduct extends Model
{
    protected function casts(): array
    {
        return [
            'condition' => ProductCondition::class,
            'deposit_amount' => 'decimal:2',
            'price' => 'decimal:2',
            'used_price' => 'decimal:2',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (RentalProduct $product) {
            if ($product->rental_category_id === null || ! $product->exists) {
                // Nothing to police yet: a brand new row cannot have pivot
                // rows pointing at it (its id does not exist until this
                // save completes), so the only possible sequence is
                // create, then attach categories, then set the canonical.
                return;
            }

            $categories = $product->categories();

            if (! $categories->exists()) {
                // No category links defined for this product at all yet.
                // This is the pre-E-03 transitional state every ETL-imported
                // product is in today: `rental:catalogue:import` sets the
                // canonical column directly and does not touch the pivot
                // (populating it is E-03's job, out of this card's scope).
                // Once at least one link exists, the invariant is policed
                // below — see the port report for the trade-off.
                return;
            }

            if (! $categories->where('rental_categories.id', $product->rental_category_id)->exists()) {
                throw new RuntimeException(
                    "RentalProduct {$product->id}: canonical rental_category_id ({$product->rental_category_id}) ".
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
        return $this->belongsTo(RentalCategory::class, 'rental_category_id');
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
        return $this->belongsToMany(RentalCategory::class, 'rental_category_product', 'rental_product_id', 'rental_category_id')
            ->withPivot('sort')
            ->orderBy('rental_category_product.sort')
            ->orderBy('rental_categories.id');
    }

    public function translations(): HasMany
    {
        return $this->hasMany(RentalProductTranslation::class);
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
