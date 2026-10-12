<?php

namespace App\Access\Actions;

use App\Access\AccessRefused;
use App\Models\Role;
use App\Models\User;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * P-248 / ADR 0031 items 5-6: the two checks every change of access passes, kept in one place so
 * that no action can forget them. They live in the ACTION, not on a screen: there is no screen yet,
 * and a screen's hidden button is not a guard.
 */
final class AccessGuard
{
    /**
     * Only full access changes roles, powers and who holds them. A role cannot raise itself: the
     * one holding a lesser role is refused, and so is the one asking to be given a greater one.
     * The actor is null for the shell (`user:role`, `user:staff`): the operator of the server.
     */
    public static function onlyFullAccess(?User $actor): void
    {
        if ($actor !== null && ! $actor->hasFullAccess()) {
            throw new AuthorizationException('Ролі й доступ змінює лише повний доступ.');
        }
    }

    /**
     * Runs the change and, if it left nobody with full access although somebody had it, undoes it.
     * Checked on the RESULT, so every route to losing the last holder is covered: a role taken
     * away, a power taken from the role, the panel pass revoked, by another hand or by their own.
     * Holders are locked while the change runs, so two simultaneous revocations cannot both pass.
     *
     * @template T
     *
     * The models the change touched are reloaded when it is refused, so the caller is not left
     * holding an object that says the change happened (the actor may be the target).
     *
     * @param  Closure(): T  $change
     * @return T
     */
    public static function keepingSomeoneInCharge(Closure $change, Model ...$touched): mixed
    {
        try {
            return DB::transaction(function () use ($change) {
                $before = self::holderIds(lock: true);
                $result = $change();

                if ($before !== [] && self::holderIds() === []) {
                    throw new AccessRefused('Останнього користувача з повним доступом не можна його позбавити: систему замкнуло б зсередини.');
                }

                return $result;
            });
        } catch (AccessRefused $refused) {
            foreach ($touched as $model) {
                $model->refresh();
            }

            throw $refused;
        }
    }

    /**
     * Users who can actually enter the panel with every power: the pass (`is_staff`) and a role
     * that holds them all.
     *
     * @return list<int>
     */
    public static function holderIds(bool $lock = false): array
    {
        $query = User::query()->where('is_staff', true)->whereIn('role', Role::fullAccessCodes())->orderBy('id');
        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->pluck('id')->map(fn ($id) => (int) $id)->all();
    }
}
