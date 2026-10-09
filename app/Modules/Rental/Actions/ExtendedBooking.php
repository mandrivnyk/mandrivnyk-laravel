<?php

namespace App\Modules\Rental\Actions;

use App\Modules\Rental\Models\Occupancy;
use App\Modules\Rental\Models\RentalBooking;
use App\Modules\Rental\Models\RentalBookingEvent;
use Illuminate\Support\Collection;

/**
 * P-176: what {@see ExtendBooking} did, and what it only noticed.
 *
 * `conflicts` are the other live bookings of the same model whose period touches the added days;
 * `unitConflicts` are those among them that have set aside one of these very units. Neither is
 * touched by the extension (ADR 0010: the system shows, the manager decides).
 */
final class ExtendedBooking
{
    /**
     * @param  Collection<int, RentalBooking>  $conflicts
     * @param  Collection<int, Occupancy>  $unitConflicts
     */
    public function __construct(
        public readonly RentalBooking $booking,
        public readonly RentalBookingEvent $event,
        public readonly string $wasTo,
        public readonly string $wasTotal,
        public readonly string $nowTotal,
        public readonly Collection $conflicts,
        public readonly Collection $unitConflicts,
    ) {}
}
