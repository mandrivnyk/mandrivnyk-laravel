<?php

namespace App\Modules\Customers\Claim;

use App\Modules\Customers\Etl\PhoneKey;
use App\Modules\Customers\Models\AccountClaim;
use App\Modules\Customers\Models\AccountClaimAttempt;
use App\Modules\Customers\Models\CustomerAccount;
use Illuminate\Support\Facades\DB;

/**
 * P-430 / ADR 0036: the DOOR in front of {@see HistoryClaim}. Naming a number is no longer enough: the claimant also
 * names a fact from the history on it ({@see ClaimProof}), and only then does the rule of P-422 decide what is handed
 * over. This class adds the condition of entry and nothing else; the classes, the dispositions and the undo are untouched.
 *
 * WHAT THE FACT PROVES: participation in an order on the number, NOT ownership of the number (see ClaimProof). The
 * door stops the targeted try by someone who knows only the number; it does not stop a relative who has seen the
 * receipt. Only an SMS code proves the number itself, and that is the owner's decision (ADR 0036).
 *
 * Three limits, in this order, each refusing WITHOUT evaluating the fact and leaving a trace in `account_claim_attempts`:
 *
 *  1. A number already claimed by this account is shown as it was (REPEAT), as in P-426. Nothing new, nothing leaked.
 *  2. {@see self::MAX_WRONG_PER_NUMBER} = 3 wrong facts for ONE number: the number is shut for this account (LOCKED), even
 *     to the right fact; the manager decides. Why 3: the fact is two things a real buyer remembers (the order number off
 *     the receipt, or what and when); a person who has not got one of them in three tries will not get it in thirty, and
 *     a guesser who knows the person is not given room to walk through products and months.
 *  3. {@see self::MAX_NUMBERS} = 3 DIFFERENT numbers per account (OVER_LIMIT), counting numbers claimed and numbers tried
 *     wrongly, not those refused for this limit. Why 3: measured 2026-10-22 on `clients`, 717 e-mails carry a number:
 *     712 carry one, 4 carry two, 1 carries three, none more; so 3 covers every person seen, and each further slot is one
 *     more person an account can aim at. A typo in a number spends a slot too, and that is accepted: the fourth number goes
 *     to the manager. The limit is per ACCOUNT; one person with several accounts is not stopped here (the registration
 *     and sign-in throttles of P-423 are what slow that), and that is named, not closed.
 *
 * P-432: the manager is the way back ({@see ClaimReopening}). Opening a number starts the count of wrong facts for it again (three more, the
 * same rule, not a second one) and lets the account name it although it has named {@see self::MAX_NUMBERS} others; the limits themselves
 * are untouched, and the attempts already written stay as they are ({@see ClaimClosures}).
 *
 * A number with no history answers as a wrong fact, so the answer is no way to ask "has this number rented".
 * The typed values are not stored; only who, which number, what came of it, when.
 */
final class ProvenClaim
{
    public const MAX_WRONG_PER_NUMBER = 3;

    public const MAX_NUMBERS = 3;

    public function __construct(private readonly HistoryClaim $claims = new HistoryClaim) {}

    public function claim(CustomerAccount $account, string $phone, ?string $name, ClaimProof $proof): ClaimResult
    {
        $key = PhoneKey::of($phone);
        if ($key === null) {
            return new ClaimResult(ClaimResult::SHORT);
        }

        $existing = AccountClaim::query()->where('customer_account_id', $account->getKey())->where('phone_key', $key)->first();
        if ($existing !== null) {
            return new ClaimResult(ClaimResult::REPEAT, $existing);
        }

        if (ClaimClosures::wrongSince($account->getKey(), $key) >= self::MAX_WRONG_PER_NUMBER) {
            $this->leave($account, $key, AccountClaimAttempt::LOCKED);

            return new ClaimResult(ClaimResult::LOCKED);
        }

        if (! $this->alreadyNamed($account, $key) && ! ClaimClosures::isOpened($account->getKey(), $key) && $this->numbersNamed($account) >= self::MAX_NUMBERS) {
            $this->leave($account, $key, AccountClaimAttempt::OVER_LIMIT);

            return new ClaimResult(ClaimResult::OVER_LIMIT);
        }

        if (! $proof->holdsOn($key)) {
            $this->leave($account, $key, AccountClaimAttempt::WRONG_FACT);

            return new ClaimResult(ClaimResult::UNPROVEN);
        }

        return $this->claims->claim($account, $phone, $name);
    }

    private function leave(CustomerAccount $account, string $key, string $outcome): void
    {
        AccountClaimAttempt::create(['customer_account_id' => $account->getKey(), 'phone_key' => $key, 'outcome' => $outcome]);
    }

    private function alreadyNamed(CustomerAccount $account, string $key): bool
    {
        return in_array($key, $this->named($account), true);
    }

    private function numbersNamed(CustomerAccount $account): int
    {
        return count($this->named($account));
    }

    /** @return list<string> the distinct numbers this account has claimed or tried wrongly (refusals for the limit do not take a slot) */
    private function named(CustomerAccount $account): array
    {
        $claimed = DB::table('account_claims')->where('customer_account_id', $account->getKey())->pluck('phone_key');
        $tried = DB::table('account_claim_attempts')->where('customer_account_id', $account->getKey())
            ->where('outcome', '!=', AccountClaimAttempt::OVER_LIMIT)->pluck('phone_key');

        return $claimed->merge($tried)->unique()->values()->all();
    }
}
