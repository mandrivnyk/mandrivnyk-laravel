<?php

namespace App\Modules\Rental\Enums;

/**
 * docs/architecture/rental-schema.md, "Тариф": `rental_tariffs.weekend_mode`,
 * nullable ("успадкувати, увімкнути, вимкнути"). Not in the task's minimum
 * enum list, but added because the document spells out an explicit,
 * closed set of values for it — see the port report.
 */
enum WeekendMode: string
{
    case Enabled = 'enabled';
    case Disabled = 'disabled';
}
