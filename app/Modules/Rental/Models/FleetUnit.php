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
#[Fillable(['catalogue_product_id', 'inventory_no', 'size', 'condition_note', 'current_location_id', 'status', 'acquired_at', 'legacy_id'])]
class FleetUnit extends Model
{
    protected static function booted(): void
    {
        static::updating(function (FleetUnit $unit): void {
            if ($unit->isDirty('status') && ! TransitionUnit::isOpenFor($unit)) {
                throw new LogicException('Unit status changes only through '.TransitionUnit::class.' (M-13).');
            }
        });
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
