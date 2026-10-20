<?php

namespace App\Modules\Rental\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * docs/architecture/rental-schema.md, "Тариф": single-row defaults table.
 *
 * P-392: only `blocked_dates` is read (by `ClosedDates`). The `weekend_*` columns are read by
 * nothing - the weekend rule is `Pricing\WeekendRule` - so a row written here changes no price.
 */
#[Fillable([
    'weekend_enabled', 'weekend_pickup_weekday', 'weekend_return_weekday',
    'weekend_billed_days', 'weekend_tier_day', 'blocked_dates',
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
