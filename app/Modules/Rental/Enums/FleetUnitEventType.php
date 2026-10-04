<?php

namespace App\Modules\Rental\Enums;

/**
 * P-103: `fleet_unit_events.type`. Three acts of a person over a booking and a
 * unit. There is no automatic type: nothing writes an event without a person.
 */
enum FleetUnitEventType: string
{
    case Issued = 'issued';
    case Returned = 'returned';
    case Inspected = 'inspected';
}
