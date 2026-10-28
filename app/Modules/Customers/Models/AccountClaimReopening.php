<?php

namespace App\Modules\Customers\Models;

use App\Models\User;
use App\Modules\Customers\Claim\ClaimReopening;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * P-432: one use of the manager's remedy, kept as the trace: who ({@see self::user()}), when (`created_at`), for which account
 * and number. Written only by {@see ClaimReopening}; never deleted or edited.
 */
#[Fillable(['customer_account_id', 'phone_key', 'kind', 'after_attempt_id', 'account_claim_id', 'was_revoked_at', 'was_revoked_by_id', 'user_id'])]
class AccountClaimReopening extends Model
{
    /** The manager opened a shut number for the account: three new tries, and a number beyond the limit may be named. */
    public const NUMBER = 'number';

    /** The manager put back a claim he had taken back. */
    public const CLAIM = 'claim';

    protected function casts(): array
    {
        return ['was_revoked_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function wasRevokedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'was_revoked_by_id');
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(CustomerAccount::class, 'customer_account_id');
    }
}
