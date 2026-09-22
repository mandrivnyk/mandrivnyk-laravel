<?php

namespace App\Modules\Rental\Enums;

/**
 * docs/architecture/rental-schema.md, "Парк" (ADR 0011): `fleet_units.status`.
 */
enum FleetUnitStatus: string
{
    case Ready = 'ready';
    case Cleaning = 'cleaning';
    case Recompleting = 'recompleting';
    case Repair = 'repair';
    case WrittenOff = 'written_off';
}
