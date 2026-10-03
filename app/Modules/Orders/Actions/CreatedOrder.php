<?php

namespace App\Modules\Orders\Actions;

use App\Modules\Orders\Models\Order;
use App\Modules\Rental\Models\RentalBooking;
use Illuminate\Support\Collection;

/**
 * What {@see CreateOrder} returns: the order and, per line in the order given,
 * the other bookings that overlap it. Conflicts are information, never an error.
 */
final class CreatedOrder
{
    /** @param list<Collection<int, RentalBooking>> $conflictsByLine */
    public function __construct(
        public readonly Order $order,
        public readonly array $conflictsByLine,
    ) {}

    public function hasConflicts(): bool
    {
        return collect($this->conflictsByLine)->contains(fn (Collection $c): bool => $c->isNotEmpty());
    }
}
