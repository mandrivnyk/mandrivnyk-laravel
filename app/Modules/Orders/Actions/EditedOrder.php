<?php

namespace App\Modules\Orders\Actions;

use App\Modules\Orders\Models\Order;
use App\Modules\Rental\Models\RentalBooking;
use Illuminate\Support\Collection;

/**
 * What {@see EditOrder} returns: the order, what changed (`[]` when the save
 * changed nothing and wrote nothing), and the conflicts of every line the edit
 * added or changed. Conflicts are information, never an error.
 */
final class EditedOrder
{
    /**
     * @param  list<string>  $changes  any of `client`, `lines`, `discount`
     * @param  list<Collection<int, RentalBooking>>  $conflictsByLine
     */
    public function __construct(
        public readonly Order $order,
        public readonly array $changes,
        public readonly array $conflictsByLine,
    ) {}

    public function changed(): bool
    {
        return $this->changes !== [];
    }

    public function hasConflicts(): bool
    {
        return collect($this->conflictsByLine)->contains(fn (Collection $c): bool => $c->isNotEmpty());
    }
}
