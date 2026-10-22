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
 * as visible as the claim was, and the same account cannot name the number again (unique (account, number)).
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

            AccountClientLink::query()->where('claim_id', $fresh->getKey())->delete();
            $fresh->forceFill(['revoked_at' => now(), 'revoked_by_id' => $actor->getKey()])->save();

            return true;
        });
    }
}
