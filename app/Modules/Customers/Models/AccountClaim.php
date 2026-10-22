<?php

namespace App\Modules\Customers\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * P-426: one act of claiming old history by phone: the account, the number, and what the rule of P-422 decided.
 * Written only by {@see \App\Modules\Customers\Claim\HistoryClaim}, undone only by
 * {@see \App\Modules\Customers\Claim\ClaimRevocation}. Never deleted (the migration restricts it).
 */
#[Fillable([
    'customer_account_id', 'phone_key', 'class', 'disposition', 'outcome', 'name_given',
    'rows_given', 'rows_withheld', 'orders_given', 'orders_withheld', 'revoked_at', 'revoked_by_id',
])]
class AccountClaim extends Model
{
    /** Everything the number allowed was handed over. */
    public const GRANTED = 'granted';

    /** Something was handed over and something was kept back for the manager. */
    public const PARTIAL = 'partial';

    /** Nothing was handed over; the manager decides. */
    public const REFERRED = 'referred';

    protected function casts(): array
    {
        return ['revoked_at' => 'datetime'];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(CustomerAccount::class, 'customer_account_id');
    }

    public function revokedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'revoked_by_id');
    }

    /** the links this act made (the pivot rows carry `claim_id`) */
    public function links(): HasMany
    {
        return $this->hasMany(AccountClientLink::class, 'claim_id');
    }

    public function isRevoked(): bool
    {
        return $this->revoked_at !== null;
    }

    /** Whether part of the history was not handed over, or the manager took it back: the buyer is told the history is incomplete. */
    public function isIncomplete(): bool
    {
        return $this->isRevoked() || $this->rows_withheld > 0;
    }
}
