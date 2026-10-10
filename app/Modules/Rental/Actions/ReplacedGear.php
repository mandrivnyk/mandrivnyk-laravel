<?php

namespace App\Modules\Rental\Actions;

use App\Modules\Rental\Models\RentalBooking;
use App\Modules\Rental\Models\RentalBookingEvent;

/** P-187: what {@see ReplaceBookedGear} did, for the notification and the order's event. Sums are stored decimals. */
final class ReplacedGear
{
    public function __construct(
        public readonly RentalBooking $booking,
        public readonly RentalBookingEvent $event,
        public readonly string $oldName,
        public readonly string $newName,
        public readonly string $wasTotal,
        public readonly string $nowTotal,
        public readonly ?string $wasDeposit,
        public readonly ?string $nowDeposit,
        public readonly int $unpinned,
    ) {}
}
