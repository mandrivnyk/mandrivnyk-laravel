<?php

namespace App\Modules\Customers\Claim;

use App\Modules\Customers\Models\AccountClaim;

/**
 * P-426: what one request to claim a number came to. `status` is one of the constants below; the three that come from
 * a recorded act ({@see AccountClaim::GRANTED}, PARTIAL, REFERRED) carry the claim.
 */
final class ClaimResult
{
    /** The number has fewer than nine digits: no key, so no rule can apply (P-55). Nothing is recorded. */
    public const SHORT = 'short';

    /** The number is carried by no client row with orders: nothing to hand over and nothing held back. Nothing is recorded. */
    public const NOTHING = 'nothing';

    /** The same account named the same number before: the stored act is shown, nothing is evaluated or written again. */
    public const REPEAT = 'repeat';

    /**
     * P-430: the fact named does not match the history on the number, or the number has no history (the two are answered
     * alike, so the answer is not a way to ask whether a number has rented). Nothing is handed over; the attempt is kept.
     */
    public const UNPROVEN = 'unproven';

    /** P-430: this number was already tried wrongly too often by this account: not evaluated, the manager decides. */
    public const LOCKED = 'locked';

    /** P-430: this account has already named as many different numbers as one account may: not evaluated, the manager decides. */
    public const OVER_LIMIT = 'over_limit';

    public function __construct(public readonly string $status, public readonly ?AccountClaim $claim = null) {}
}
