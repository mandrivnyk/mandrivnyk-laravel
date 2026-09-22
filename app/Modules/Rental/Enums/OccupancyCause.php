<?php

namespace App\Modules\Rental\Enums;

/**
 * docs/architecture/rental-schema.md, "Головна ідея" (ADR 0011):
 * `occupancies.cause`. `Booking`/`TransitOut`/`TransitBack` originate from a
 * `rental_bookings` row; `Servicing` rows have no booking at all.
 */
enum OccupancyCause: string
{
    case Booking = 'booking';
    case TransitOut = 'transit_out';
    case TransitBack = 'transit_back';
    case Servicing = 'servicing';
    case Transfer = 'transfer';
}
