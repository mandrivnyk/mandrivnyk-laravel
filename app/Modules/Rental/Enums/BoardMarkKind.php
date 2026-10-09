<?php

namespace App\Modules\Rental\Enums;

/**
 * P-178: the four things the occupancy board marks with a short letter. The set is closed: a fifth
 * mark would be a new thing the board can show, not a caption. The enum order is the legend order.
 */
enum BoardMarkKind: string
{
    case Start = 'start';
    case End = 'end';
    case Verbal = 'verbal';
    case Pinned = 'pinned';
}
