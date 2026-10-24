<?php

namespace App\Modules\Customers\Claim;

use App\Models\User;
use App\Modules\Customers\Models\AccountClaim;
use App\Modules\Customers\Models\AccountClientLink;
use Illuminate\Support\Facades\DB;

/**
 * P-426: the manager takes a claim back. Exactly the links this act made go ({@see AccountClientLink} rows with its
 * `claim_id`); a link with none is not touched - the checkout made such links until P-429 stopped linking at all, so
 * today only a fixture creates one, and the distinction is kept because it is what says "take back only this act". The act stays, marked with who and when, so the undo is
 * as visible as the claim was. P-432: it is no longer a sentence. The act is not deleted and (account, number) stays unique, so the account
 * cannot name the number AGAIN; the way back is the manager's ({@see ClaimReopening::reinstate()}), who puts the same act back. The `clients.id`
 * whose links go are kept in `revoked_clients`, so putting it back restores exactly them.
 * `clients` and `orders` are not touched here either: the orders were never moved.
 */
final class ClaimRevocation
{
    /** @return bool true when this call undid it, false when it had been undone already (nothing is written twice) */
    public static function revoke(AccountClaim $claim, User $actor): bool
    {
        return DB::transaction(function () use ($claim, $actor): bool {
            $fresh = AccountClaim::query()->lockForUpdate()->findOrFail($claim->getKey());
            if ($fresh->isRevoked()) {
                return false;
            }

            $removed = AccountClientLink::query()->where('claim_id', $fresh->getKey())->pluck('client_id')->map(fn ($id): int => (int) $id)->all();
            AccountClientLink::query()->where('claim_id', $fresh->getKey())->delete();
            $fresh->forceFill(['revoked_at' => now(), 'revoked_by_id' => $actor->getKey(), 'revoked_clients' => $removed])->save();

            return true;
        });
    }
}
