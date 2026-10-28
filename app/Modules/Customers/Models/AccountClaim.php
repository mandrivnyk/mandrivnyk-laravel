<?php

namespace App\Modules\Customers\Models;

use App\Models\User;
use App\Modules\Customers\Claim\ClaimRevocation;
use App\Modules\Customers\Claim\HistoryClaim;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * P-426: one act of claiming old history by phone: the account, the number, and what the rule of P-422 decided.
 * Written only by {@see HistoryClaim}, undone only by
 * {@see ClaimRevocation}. Never deleted (the migration restricts it).
 */
#[Fillable([
    'customer_account_id', 'phone_key', 'class', 'disposition', 'outcome', 'name_given',
    'rows_given', 'rows_withheld', 'orders_given', 'orders_withheld', 'revoked_at', 'revoked_by_id', 'revoked_clients',
    'resolution', 'resolution_reason', 'resolved_clients', 'resolved_at', 'resolved_by_id',
])]
class AccountClaim extends Model
{
    /** Everything the number allowed was handed over. */
    public const GRANTED = 'granted';

    /** Something was handed over and something was kept back for the manager. */
    public const PARTIAL = 'partial';

    /** Nothing was handed over; the manager decides. */
    public const REFERRED = 'referred';

    /** P-431: the manager handed over rows the number alone did not give. */
    public const HANDED = 'handed';

    /** P-431: the manager refused; nothing more is handed over for this claim. */
    public const REFUSED = 'refused';

    protected function casts(): array
    {
        return ['revoked_at' => 'datetime', 'resolved_at' => 'datetime', 'resolved_clients' => 'array', 'revoked_clients' => 'array'];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(CustomerAccount::class, 'customer_account_id');
    }

    public function resolvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by_id');
    }

    public function revokedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'revoked_by_id');
    }

    /** P-432: the times a manager put this act back after taking it back (the trace of the undo of the undo) */
    public function reinstatements(): HasMany
    {
        return $this->hasMany(AccountClaimReopening::class, 'account_claim_id')->where('kind', AccountClaimReopening::CLAIM);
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

    /** P-431: the manager's decision has been made (handed or refused). */
    public function isResolved(): bool
    {
        return $this->resolved_at !== null;
    }

    /**
     * P-431: the claim waits for a person: its class sends the rest to a manager (`disposition` = manager), something was
     * kept back, nobody has decided and it has not been taken back.
     */
    public function isAwaiting(): bool
    {
        return $this->disposition === 'manager' && $this->rows_withheld > 0 && ! $this->isResolved() && ! $this->isRevoked();
    }

    public function scopeAwaiting(Builder $query): void
    {
        $query->where('disposition', 'manager')->where('rows_withheld', '>', 0)->whereNull('resolved_at')->whereNull('revoked_at');
    }

    /**
     * P-431: what the buyer is told about a claim that went to a manager: `awaiting`, `handed`, `refused`, or null when the
     * claim never needed a person (or was taken back, which the existing notice covers).
     */
    public function managerState(): ?string
    {
        if ($this->isRevoked()) {
            return null;
        }

        return $this->isResolved() ? $this->resolution : ($this->isAwaiting() ? 'awaiting' : null);
    }

    /** Whether part of the history was not handed over, or the manager took it back: the buyer is told the history is incomplete. */
    public function isIncomplete(): bool
    {
        return $this->isRevoked() || $this->rows_withheld > 0;
    }
}
