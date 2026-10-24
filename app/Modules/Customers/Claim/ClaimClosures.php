<?php

namespace App\Modules\Customers\Claim;

use App\Modules\Customers\Models\AccountClaim;
use App\Modules\Customers\Models\AccountClaimAttempt;
use App\Modules\Customers\Models\AccountClaimReopening;
use App\Modules\Customers\Models\Client;
use App\Modules\Customers\Models\CustomerAccount;
use Illuminate\Support\Facades\DB;

/**
 * P-432: which numbers are SHUT for which account, read from the trace of P-430 and the openings of the manager. One
 * place, so the door ({@see ProvenClaim}), the manager's list and the buyer's cabinet cannot disagree.
 *
 * A pair (account, number) is shut when no claim exists for it and either
 *  - LOCKED: the wrong facts since the last opening reach {@see ProvenClaim::MAX_WRONG_PER_NUMBER}. This is true from the THIRD
 *    wrong fact on, not from the fourth try that gets the refusal: the person is shut out the moment the third one misses,
 *    and that is also the moment the manager should see it; or
 *  - OVER_LIMIT: since the last opening the account was refused a number for naming too many.
 *
 * "Since the last opening" is an attempt id (`after_attempt_id`), not a time: two attempts in one second do not blur it,
 * and nothing in `account_claim_attempts` is changed or deleted, so the guesses stay on record.
 */
final class ClaimClosures
{
    public const LOCKED = 'locked';

    public const OVER_LIMIT = 'over_limit';

    /** The highest attempt id the manager's last opening of this number covered; 0 when it was never opened. */
    public static function watermark(int $accountId, string $key): int
    {
        return (int) AccountClaimReopening::query()->where('customer_account_id', $accountId)->where('phone_key', $key)
            ->where('kind', AccountClaimReopening::NUMBER)->max('after_attempt_id');
    }

    public static function isOpened(int $accountId, string $key): bool
    {
        return AccountClaimReopening::query()->where('customer_account_id', $accountId)->where('phone_key', $key)
            ->where('kind', AccountClaimReopening::NUMBER)->exists();
    }

    /** The wrong facts that count towards the lock: those after the last opening. */
    public static function wrongSince(int $accountId, string $key): int
    {
        return AccountClaimAttempt::query()->where('customer_account_id', $accountId)->where('phone_key', $key)
            ->where('outcome', AccountClaimAttempt::WRONG_FACT)->where('id', '>', self::watermark($accountId, $key))->count();
    }

    public static function stateOf(int $accountId, string $key): ?string
    {
        if (AccountClaim::query()->where('customer_account_id', $accountId)->where('phone_key', $key)->exists()) {
            return null;
        }
        if (self::wrongSince($accountId, $key) >= ProvenClaim::MAX_WRONG_PER_NUMBER) {
            return self::LOCKED;
        }
        $overLimit = AccountClaimAttempt::query()->where('customer_account_id', $accountId)->where('phone_key', $key)
            ->where('outcome', AccountClaimAttempt::OVER_LIMIT)->where('id', '>', self::watermark($accountId, $key))->exists();

        return $overLimit ? self::OVER_LIMIT : null;
    }

    /** @return list<array{phone_key: string, state: string}> the numbers shut for this account (the buyer is told, so he knows whom to ask) */
    public static function forAccount(CustomerAccount $account): array
    {
        $shut = [];
        $keys = AccountClaimAttempt::query()->where('customer_account_id', $account->getKey())->orderBy('id')->distinct()->pluck('phone_key');
        foreach ($keys as $key) {
            $state = self::stateOf($account->getKey(), (string) $key);
            if ($state !== null) {
                $shut[] = ['phone_key' => (string) $key, 'state' => $state];
            }
        }

        return $shut;
    }

    /**
     * Every shut pair, for the manager's list, newest trace first.
     *
     * @return list<array{account: CustomerAccount, phone_key: string, state: string, wrong: int, last_at: mixed, client_rows: int, openings: int, last_opening: ?AccountClaimReopening}>
     */
    public static function all(): array
    {
        $pairs = DB::table('account_claim_attempts')->selectRaw('customer_account_id, phone_key, max(id) as last_id')
            ->groupBy('customer_account_id', 'phone_key')->orderByDesc('last_id')->get();
        $accounts = CustomerAccount::query()->whereIn('id', $pairs->pluck('customer_account_id')->unique())->get()->keyBy('id');

        $rows = [];
        foreach ($pairs as $pair) {
            $state = self::stateOf((int) $pair->customer_account_id, $pair->phone_key);
            if ($state === null) {
                continue;
            }
            $openings = AccountClaimReopening::query()->where('customer_account_id', $pair->customer_account_id)->where('phone_key', $pair->phone_key)
                ->where('kind', AccountClaimReopening::NUMBER)->with('user')->orderBy('id')->get();
            $rows[] = [
                'account' => $accounts[$pair->customer_account_id], 'phone_key' => $pair->phone_key, 'state' => $state,
                'wrong' => self::wrongSince((int) $pair->customer_account_id, $pair->phone_key),
                'last_at' => AccountClaimAttempt::query()->find($pair->last_id)?->created_at,
                'client_rows' => Client::query()->where('phone_key', $pair->phone_key)->count(),
                'openings' => $openings->count(), 'last_opening' => $openings->last(),
            ];
        }

        return $rows;
    }
}
