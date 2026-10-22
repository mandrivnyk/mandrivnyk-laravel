<?php

namespace App\Modules\Customers\Claim;

use App\Models\User;
use App\Modules\Customers\Models\AccountClaim;
use Illuminate\Support\Facades\DB;

/**
 * P-431: the manager's two answers to a claim that waits for a person ({@see AccountClaim::isAwaiting()}): hand over the
 * rows the manager names, or refuse. NO RULE OF P-422 IS CHANGED: which classes go to a manager, and what the automatic
 * hand-over gives, stays in {@see PhoneGroupClass} and {@see HistoryClaim}. This only gives the manager a tool for what
 * those classes already left to him.
 *
 * HANDING OVER IS THE SAME ACT AS THE AUTOMATIC ONE: a row of `customer_account_client` with THIS claim's `claim_id`
 * (the claim is not copied, not replaced), so {@see ClaimRevocation} removes the automatic and the manual links alike,
 * and nothing else. Counters of the act move with it.
 *
 * WHAT IS NEVER HANDED OVER, by a person either: a staff row (the analyzer's own test, the same as in HistoryClaim), a
 * row another account already owns (UNIQUE(client_id)), a row with no orders, a row this account already has. Asking for
 * one of them stops the whole decision and writes nothing. One decision per claim: the second answer is not written.
 *
 * Both answers need a reason (the manager says why) and leave who, when and, for a hand-over, which `clients.id`.
 */
final class ClaimDecision
{
    public const FREE = 'free';

    public const STAFF = 'staff';

    public const ELSEWHERE = 'elsewhere';

    public const GIVEN = 'given';

    public const EMPTY = 'empty';

    /**
     * Every row on the number of the claim, with what the manager needs to see and whether it can be handed over.
     *
     * @return list<array{id: int, name: ?string, email: ?string, orders: int, numbers: list<int>, state: string}>
     */
    public static function rows(AccountClaim $claim): array
    {
        $analyzer = new PhoneGroupAnalyzer;
        [$clients, $orders] = $analyzer->load($claim->phone_key);
        $staff = $analyzer->analyze($clients, $orders)['staff_rows'];
        $ids = array_keys($clients);

        $mine = DB::table('customer_account_client')->where('customer_account_id', $claim->customer_account_id)->whereIn('client_id', $ids)->pluck('client_id')->map(fn ($i): int => (int) $i)->all();
        $others = DB::table('customer_account_client')->where('customer_account_id', '!=', $claim->customer_account_id)->whereIn('client_id', $ids)->pluck('client_id')->map(fn ($i): int => (int) $i)->all();

        $rows = [];
        foreach ($clients as $id => $client) {
            $numbers = array_values(array_map(fn (array $o): int => $o['number'], array_filter($orders, fn (array $o): bool => $o['client'] === $id)));
            sort($numbers);
            $state = match (true) {
                $numbers === [] => self::EMPTY,
                isset($staff[$id]) => self::STAFF,
                in_array($id, $mine, true) => self::GIVEN,
                in_array($id, $others, true) => self::ELSEWHERE,
                default => self::FREE,
            };
            $rows[] = ['id' => (int) $id, 'name' => $client['name'], 'email' => $client['email'], 'orders' => count($numbers), 'numbers' => $numbers, 'state' => $state];
        }

        return $rows;
    }

    /**
     * @param  list<int>  $clientIds  rows to hand over; each must be {@see self::FREE}
     * @return bool true when written, false when the claim is no longer waiting (decided, taken back) and nothing was written
     *
     * @throws \DomainException a row cannot be handed over, nothing chosen, or no reason
     */
    public static function hand(AccountClaim $claim, User $actor, array $clientIds, string $reason): bool
    {
        $reason = self::reason($reason);
        $clientIds = array_values(array_unique(array_map('intval', $clientIds)));
        if ($clientIds === []) {
            throw new \DomainException('Не обрано жодного рядка.');
        }

        return DB::transaction(function () use ($claim, $actor, $clientIds, $reason): bool {
            $fresh = AccountClaim::query()->lockForUpdate()->findOrFail($claim->getKey());
            if (! $fresh->isAwaiting()) {
                return false;
            }

            $rows = collect(self::rows($fresh))->keyBy('id');
            foreach ($clientIds as $id) {
                $state = $rows[$id]['state'] ?? null;
                if ($state !== self::FREE) {
                    throw new \DomainException(match ($state) {
                        self::STAFF => 'Рядок персоналу не віддається нікому.',
                        self::ELSEWHERE => 'Рядок уже належить іншому акаунту.',
                        self::GIVEN => 'Цей рядок акаунт уже має.',
                        self::EMPTY => 'У рядка немає замовлень.',
                        default => 'Рядка немає на цьому номері.',
                    });
                }
            }

            $now = now();
            foreach ($clientIds as $id) {
                $inserted = DB::table('customer_account_client')->insertOrIgnore([
                    'customer_account_id' => $fresh->customer_account_id, 'client_id' => $id, 'claim_id' => $fresh->getKey(), 'created_at' => $now, 'updated_at' => $now,
                ]);
                if ($inserted === 0) { // taken between the check and the insert; the transaction rolls the rest back
                    throw new \DomainException('Рядок уже належить іншому акаунту.');
                }
            }

            $orders = (int) $rows->only($clientIds)->sum('orders');
            $withheld = max(0, $fresh->rows_withheld - count($clientIds));
            $fresh->forceFill([
                'rows_given' => $fresh->rows_given + count($clientIds), 'rows_withheld' => $withheld,
                'orders_given' => $fresh->orders_given + $orders, 'orders_withheld' => max(0, $fresh->orders_withheld - $orders),
                'outcome' => $withheld === 0 ? AccountClaim::GRANTED : AccountClaim::PARTIAL,
                'resolution' => AccountClaim::HANDED, 'resolution_reason' => $reason, 'resolved_clients' => $clientIds,
                'resolved_at' => $now, 'resolved_by_id' => $actor->getKey(),
            ])->save();

            return true;
        });
    }

    /** @return bool true when written, false when the claim is no longer waiting */
    public static function refuse(AccountClaim $claim, User $actor, string $reason): bool
    {
        $reason = self::reason($reason);

        return DB::transaction(function () use ($claim, $actor, $reason): bool {
            $fresh = AccountClaim::query()->lockForUpdate()->findOrFail($claim->getKey());
            if (! $fresh->isAwaiting()) {
                return false;
            }

            $fresh->forceFill([
                'resolution' => AccountClaim::REFUSED, 'resolution_reason' => $reason, 'resolved_clients' => [],
                'resolved_at' => now(), 'resolved_by_id' => $actor->getKey(),
            ])->save();

            return true;
        });
    }

    private static function reason(string $reason): string
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw new \DomainException('Напишіть причину.');
        }

        return $reason;
    }
}
