<?php

namespace App\Modules\Orders\Policies;

use App\Models\User;
use App\Modules\Orders\Models\OrderStatusLabel;

/**
 * P-91: the owner's trust, as for orders. Renaming only: `create` and
 * `delete` are false for everyone, because a new status is a new rule
 * (ADR 0010), not a caption.
 */
class OrderStatusLabelPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasFullAccess();
    }

    public function view(User $user, OrderStatusLabel $label): bool
    {
        return $user->hasFullAccess();
    }

    public function update(User $user, OrderStatusLabel $label): bool
    {
        return $user->hasFullAccess();
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function delete(User $user, OrderStatusLabel $label): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
