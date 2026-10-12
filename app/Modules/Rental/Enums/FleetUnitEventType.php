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
    /** P-195: handed to the post for a client (`transit_out` opens). */
    case Dispatched = 'dispatched';
    /** P-195: the client handed it to the post on the way back (`transit_back` opens). */
    case SentBack = 'sent_back';
    /** P-195: somebody confirmed the thing arrived; the open transit closes. Time never closes it. */
    case Arrived = 'arrived';
    /** P-232: the issue was a mistake; the thing never left. Not a return. */
    case IssueCancelled = 'issue_cancelled';
}
