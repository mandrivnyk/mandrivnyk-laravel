<?php

namespace App\Modules\Rental\Models;

use App\Modules\Rental\Pricing\WeekendRule;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * P-392: the closed days of the shop, and nothing else. The weekend rule is
 * {@see WeekendRule} - a constant, by the owner's decision of
 * 2026-10-20 - and the five `weekend_*` columns went with it, as did the three nothing read
 * before them. Closed days stay because they are DATA: they change, and `ClosedDates` reads them.
 *
 * There is therefore nothing here a row could say about pricing. That is the point of the card,
 * not an omission.
 */
#[Fillable(['blocked_dates'])]
class RentalSetting extends Model
{
    protected function casts(): array
    {
        return [
            'blocked_dates' => 'array',
        ];
    }
}
