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
    /**
     * P-551: a person edited the fields of the unit's card (variant, inventory number, place, date, condition note).
     * It carries no change of state: `to_status` only holds the state the unit had then, because the column is NOT NULL.
     */
    case Edited = 'edited';

    /**
     * P-234: the words of an event, as the unit journal shows them; the codes stay in the database.
     * P-683: said in the language of the panel (nothing translated is stored).
     * A state named in an event is read from {@see FleetUnitStatus::label()}, never written here.
     */
    public function label(): string
    {
        return match ($this) {
            self::Issued => __('Видано'),
            self::Returned => __('Прийнято назад'),
            self::Inspected => __('Огляд'),
            self::StatusChanged => __('Зміна стану'),
            self::Reinstated => __('Повернено в парк'),
            self::Pinned => __('Закріплено за бронню'),
            self::Unpinned => __('Закріплення знято'),
            self::Dispatched => __('Передано пошті'),
            self::SentBack => __('Клієнт відправив назад'),
            self::Arrived => __('Прибуло'),
            self::IssueCancelled => __('Видачу скасовано'),
            self::Edited => __('Правка картки'),
        };
    }
}
