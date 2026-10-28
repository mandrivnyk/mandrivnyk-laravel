<?php

namespace App\Modules\Rental\Deposit;

use App\Modules\Rental\Actions\TakeOrderDeposit;
use App\Modules\Rental\Enums\DepositKind;
use App\Modules\Rental\Models\Deposit;
use Illuminate\Support\Collection;

/**
 * P-270: money plus a document is ONE taking of two rows (ADR 0015 keeps them two rows). There is no
 * column that joins them, so the join is the taking itself: {@see TakeOrderDeposit}
 * writes both with the same `held_at` and `held_by`, and two rows of one order that agree on both, one
 * money and one document, are a pair. A time is not a key, so this is read narrowly: a time with anything
 * other than exactly one money row and one document row is not a pair, and is never guessed into one.
 */
final class DepositSets
{
    /**
     * @param  Collection<int, Deposit>  $deposits  the deposits of ONE order
     * @return array<int, Deposit> the partner of each paired deposit, by the id of the deposit it belongs to
     */
    public static function partners(Collection $deposits): array
    {
        $partners = [];
        $groups = $deposits->filter(fn (Deposit $d): bool => $d->held_at !== null && $d->held_by !== null)
            ->groupBy(fn (Deposit $d): string => $d->held_at->getTimestamp().'/'.$d->held_by);

        foreach ($groups as $group) {
            $documents = $group->filter(fn (Deposit $d): bool => $d->kind === DepositKind::Document);
            $money = $group->reject(fn (Deposit $d): bool => $d->kind === DepositKind::Document);
            if ($documents->count() === 1 && $money->count() === 1) {
                $partners[$documents->first()->id] = $money->first();
                $partners[$money->first()->id] = $documents->first();
            }
        }

        return $partners;
    }
}
