<?php

namespace App\Modules\Rental\Models;

use App\Models\User;
use App\Modules\Rental\Enums\FleetUnitEventType;
use App\Modules\Rental\Enums\FleetUnitStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * docs/architecture/rental-schema.md, "Парк" (ADR 0013): "Дія без людини
 * пишеться без актора" — `actor_id` is nullable.
 */
#[Fillable(['fleet_unit_id', 'actor_id', 'location_id', 'type', 'occurred_at', 'from_status', 'to_status', 'note'])]
class FleetUnitEvent extends Model
{
    protected function casts(): array
    {
        return [
            'type' => FleetUnitEventType::class,
            'occurred_at' => 'datetime',
            'from_status' => FleetUnitStatus::class,
            'to_status' => FleetUnitStatus::class,
        ];
    }

    public function fleetUnit(): BelongsTo
    {
        return $this->belongsTo(FleetUnit::class);
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }
}
