<?php

namespace App\Modules\Rental\Enums;

/**
 * P-103, M-13: `fleet_unit_events.type`. Acts of a person over a booking and a
 * unit; `status_changed` is a change of status outside an inspection (write-off, repair). There is no automatic type: nothing writes an event without a person.
 */
enum FleetUnitEventType: string
{
    case Issued = 'issued';
    case Returned = 'returned';
    case Inspected = 'inspected';
    case StatusChanged = 'status_changed';
    /** P-190: a written-off unit taken back into the park, with a reason; the only way out of `written_off`. */
    case Reinstated = 'reinstated';
    /** P-118: a unit set aside for a booking before issue, and taken back. */
    case Pinned = 'pinned';
    case Unpinned = 'unpinned';
}
