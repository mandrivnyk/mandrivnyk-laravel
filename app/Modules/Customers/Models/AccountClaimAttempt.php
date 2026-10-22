<?php

namespace App\Modules\Customers\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * P-430: one REFUSED attempt to claim a number, kept so that a manager sees who tried which number and how many times.
 * Written only by {@see \App\Modules\Customers\Claim\ProvenClaim}. The typed values are not stored.
 */
#[Fillable(['customer_account_id', 'phone_key', 'outcome'])]
class AccountClaimAttempt extends Model
{
    /** The fact named did not match any order on the number (or the number has no orders: the answer is the same). */
    public const WRONG_FACT = 'wrong_fact';

    /** The number had already been tried wrongly {@see \App\Modules\Customers\Claim\ProvenClaim::MAX_WRONG_PER_NUMBER} times: not evaluated. */
    public const LOCKED = 'locked';

    /** The account had already named {@see \App\Modules\Customers\Claim\ProvenClaim::MAX_NUMBERS} other numbers: not evaluated. */
    public const OVER_LIMIT = 'over_limit';

    public function account(): BelongsTo
    {
        return $this->belongsTo(CustomerAccount::class, 'customer_account_id');
    }
}
