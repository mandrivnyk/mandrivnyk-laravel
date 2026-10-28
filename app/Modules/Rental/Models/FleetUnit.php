<?php

namespace App\Modules\Rental\Models;

use App\Modules\Rental\Actions\TransitionUnit;
use App\Modules\Rental\Enums\FleetUnitStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/**
 * docs/architecture/rental-schema.md, "Парк" (ADR 0011).
 */
#[Fillable(['catalogue_product_id', 'inventory_no', 'size', 'catalogue_product_variant_id', 'condition_note', 'current_location_id', 'status', 'acquired_at', 'legacy_id'])]
class FleetUnit extends Model
{
    protected static function booted(): void
    {
        // P-107: units exist only for a model tracked unit by unit; a counted model has
        // a capacity and no units. Enforced here so a forged request cannot get around the form.
        static::creating(function (FleetUnit $unit): void {
            if (! CatalogueProduct::query()->whereKey($unit->catalogue_product_id)->where('tracks_units', true)->exists()) {
                throw new LogicException('A unit can only be added to a model that is tracked unit by unit (P-107).');
            }
            static::assertVariantIsOfTheSameProduct($unit);
        });

        static::updating(function (FleetUnit $unit): void {
            static::assertVariantIsOfTheSameProduct($unit);
            if ($unit->isDirty('status') && ! TransitionUnit::isOpenFor($unit)) {
                throw new LogicException('Unit status changes only through '.TransitionUnit::class.' (M-13).');
            }
        });
    }

    /**
     * P-538: the variant a unit names is a variant of the unit's own product - enforced here, so a forged request
     * cannot get around the form that offers only that product's variants.
     */
    private static function assertVariantIsOfTheSameProduct(FleetUnit $unit): void
    {
        if ($unit->catalogue_product_variant_id === null) {
            return;
        }
        $isOurs = CatalogueProductVariant::query()
            ->whereKey($unit->catalogue_product_variant_id)
            ->where('catalogue_product_id', $unit->catalogue_product_id)
            ->exists();
        if (! $isOurs) {
            throw new LogicException('A unit can only name a variant of its own product (P-538).');
        }
    }

    protected function casts(): array
    {
        return [
            'status' => FleetUnitStatus::class,
            'acquired_at' => 'date',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(CatalogueProduct::class, 'catalogue_product_id');
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(CatalogueProductVariant::class, 'catalogue_product_variant_id');
    }

    public function currentLocation(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'current_location_id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(FleetUnitEvent::class);
    }

    public function occupancies(): HasMany
    {
        return $this->hasMany(Occupancy::class);
    }
}
