<?php

namespace App\Modules\Rental\Enums;

/**
 * docs/architecture/rental-schema.md, "Локації" (ADR 0012).
 *
 * Availability differs by role: rental and used-item sale count only
 * `Customer` locations; new-item sale sums across all locations.
 */
enum LocationRole: string
{
    case Customer = 'customer';
    case Storage = 'storage';
}
