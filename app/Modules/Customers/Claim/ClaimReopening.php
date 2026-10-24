<?php

namespace App\Modules\Customers\Claim;

use App\Models\User;
use App\Modules\Customers\Models\AccountClaim;
use App\Modules\Customers\Models\AccountClaimAttempt;
use App\Modules\Customers\Models\AccountClaimReopening;
use App\Modules\Customers\Models\CustomerAccount;
use Illuminate\Support\Facades\DB;

/**
 * P-432: the way back, and it is the MANAGER's. There is no SMS (ADR 0036) and no self-service: the buyer cannot open
 * a shut number or put back a claim, by a button or by waiting, because then the limits of P-430 would stop nothing. Both
 * acts here are manual, one account and one number at a time, and each writes a row of `account_claim_reopenings`.
 *
 * ONE RULE, NOT TWO: opening a number gives the account the same three tries P-430 gave it ({@see ProvenClaim::MAX_WRONG_PER_NUMBER}),
 * not a stricter "one try" kept apart. A second rule would make the next reader ask which one applies here; the gate is the
 * manager in both cases and every opening leaves its trace. The limits are untouched: the number of the limit and the lock
 * are read as before, only counted from the last opening ({@see ClaimClosures}); the attempts are kept.
 *
 * TAKING A CLAIM BACK IS NOT A SENTENCE: {@see self::reinstate()} puts the same act back instead of letting the account name
 * the number again. Why this and not "the account names it again": the undo is the manager's decision, and a decision
 * the account can walk round by naming the number once more is no decision; and `unique (account, number)` keeps the history of
 * one act per number, which a second claim would split. What goes back is EXACTLY what the undo removed; if that cannot be told
 * for sure, nothing is written.
 */
final class ClaimReopening
{
    /** @return bool true when the number was opened, false when it was not shut (nothing is written twice) */
    public static function openNumber(CustomerAccount $account, string $phoneKey, User $actor): bool
    {
        return DB::transaction(function () use ($account, $phoneKey, $actor): bool {
            CustomerAccount::query()->lockForUpdate()->findOrFail($account->getKey()); // two clicks are told apart: the second finds it open
            if (ClaimClosures::stateOf($account->getKey(), $phoneKey) === null) {
                return false;
            }

            AccountClaimReopening::create([
                'customer_account_id' => $account->getKey(), 'phone_key' => $phoneKey, 'kind' => AccountClaimReopening::NUMBER,
                'after_attempt_id' => (int) AccountClaimAttempt::query()->where('customer_account_id', $account->getKey())->where('phone_key', $phoneKey)->max('id'),
                'user_id' => $actor->getKey(),
            ]);

            return true;
        });
    }

    /**
     * @return bool true when the claim was put back, false when it was not taken back
     *
     * @throws \DomainException the rows to put back cannot be told for sure, or one of them belongs to another account now
     */
    public static function reinstate(AccountClaim $claim, User $actor): bool
    {
        return DB::transaction(function () use ($claim, $actor): bool {
            $fresh = AccountClaim::query()->lockForUpdate()->findOrFail($claim->getKey());
            if (! $fresh->isRevoked()) {
                return false;
            }

            $ids = self::rowsToPutBack($fresh);
            $now = now();
            foreach ($ids as $id) {
                $inserted = DB::table('customer_account_client')->insertOrIgnore([
                    'customer_account_id' => $fresh->customer_account_id, 'client_id' => $id, 'claim_id' => $fresh->getKey(), 'created_at' => $now, 'updated_at' => $now,
                ]);
                if ($inserted === 0) { // the transaction rolls the rest back
                    throw new \DomainException('Рядок '.$id.' уже привʼязаний до акаунта; нічого не повернуто.');
                }
            }

            AccountClaimReopening::create([
                'customer_account_id' => $fresh->customer_account_id, 'phone_key' => $fresh->phone_key, 'kind' => AccountClaimReopening::CLAIM,
                'account_claim_id' => $fresh->getKey(), 'was_revoked_at' => $fresh->revoked_at, 'was_revoked_by_id' => $fresh->revoked_by_id, 'user_id' => $actor->getKey(),
            ]);
            $fresh->forceFill(['revoked_at' => null, 'revoked_by_id' => null, 'revoked_clients' => null])->save();

            return true;
        });
    }

    /**
     * What the undo removed. Recorded at the undo ({@see ClaimRevocation}) when it was taken back after P-432. A claim taken back before has
     * no record: the rows are then derived by the rule and TRUSTED ONLY IF they agree with what the claim itself recorded as given (rows
     * and orders, the rows a manager handed over included). A rule that gives something else now - a row has become another account's,
     * a confirmed e-mail changed - is not guessed at: nothing is put back and the manager is told.
     *
     * @return list<int>
     */
    private static function rowsToPutBack(AccountClaim $claim): array
    {
        $ids = $claim->revoked_clients;
        if (is_array($ids)) {
            return array_values(array_map('intval', $ids));
        }

        $account = CustomerAccount::query()->findOrFail($claim->customer_account_id);
        $derived = array_values(array_unique([...(new HistoryClaim)->given($account, $claim->phone_key, $claim->name_given), ...array_map('intval', $claim->resolved_clients ?? [])]));
        sort($derived);
        [, $orders] = (new PhoneGroupAnalyzer)->load($claim->phone_key);
        $ordersOf = count(array_filter($orders, fn (array $o): bool => in_array($o['client'], $derived, true)));

        if (count($derived) !== $claim->rows_given || $ordersOf !== $claim->orders_given) {
            throw new \DomainException('Правило тепер віддає не те, що було віддано цією заявкою ('.count($derived).' рядків замість '.$claim->rows_given.'). Автоматично не повертаємо: потрібне рішення розробника.');
        }

        return $derived;
    }
}
