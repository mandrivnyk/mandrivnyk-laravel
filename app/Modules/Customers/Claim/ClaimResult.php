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

    public function __construct(public readonly string $status, public readonly ?AccountClaim $claim = null) {}
}
