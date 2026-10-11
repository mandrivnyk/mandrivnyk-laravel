<?php

namespace App\Modules\Orders\Policies;

use App\Models\User;
use App\Modules\Orders\Models\Order;

/**
 * P-67 / ADR 0028: orders carry the client's name, phone and address; only
 * full access sees them.
 */
class OrderPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasFullAccess();
    }

    public function view(User $user, Order $order): bool
    {
        return $user->hasFullAccess();
    }

    /** P-86: taking an order by phone is the same trust as reading orders. */
    public function create(User $user): bool
    {
        return $user->hasFullAccess();
    }

    /**
     * P-84: moving an order along is the same trust as reading it. Whether
     * the order may change at all (imported ones may not, P-85) is the
     * operation's rule, not the role's.
     */
    public function transition(User $user, Order $order): bool
    {
        return $user->hasFullAccess();
    }

    /**
     * P-132: correcting an order is the same trust as taking one. Whether this
     * order may be corrected (imported ones may not, P-85/ADR 0029) is
     * {@see \App\Modules\Orders\Actions\EditOrder}'s rule, not the role's.
     */
    public function update(User $user, Order $order): bool
    {
        return $user->hasFullAccess();
    }

    /** P-220: a note in the journal is the same trust as reading the order. */
    public function leaveNote(User $user, Order $order): bool
    {
        return $user->hasFullAccess();
    }
}
