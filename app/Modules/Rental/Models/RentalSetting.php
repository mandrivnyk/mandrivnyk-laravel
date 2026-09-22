<?php

namespace App\Modules\Rental\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * docs/architecture/rental-schema.md, "Тариф": single-row defaults table.
 */
#[Fillable([
    'weekend_enabled', 'weekend_pickup_weekday', 'weekend_return_weekday',
    'weekend_billed_days', 'weekend_tier_day', 'min_rental_days',
    'min_lead_days', 'max_advance_days', 'blocked_dates',
])]
class RentalSetting extends Model
{
    protected function casts(): array
    {
        return [
            'weekend_enabled' => 'boolean',
            'blocked_dates' => 'array',
        ];
    }
}
