<?php

namespace App\Modules\Rental\Deposit;

use App\Modules\Orders\Filament\OrderCardPresenter;
use App\Modules\Rental\Enums\DepositKind;
use App\Modules\Rental\Enums\DepositStatus;
use App\Modules\Rental\Models\Deposit;

/**
 * P-168: the words of the deposit screens, in one place so the order card and the list of open
 * deposits say the same thing. Sums are whole hryvnias (the owner's rule); the stored decimals
 * are not touched.
 */
final class DepositWords
{
    public static function status(DepositStatus $status): string
    {
        return match ($status) {
            DepositStatus::Expected => 'Очікується',
            DepositStatus::Held => 'На руках',
            DepositStatus::Returned => 'Повернуто',
            DepositStatus::PartiallyReturned => 'Повернуто частково',
            DepositStatus::Withheld => 'Утримано',
        };
    }

    public static function kind(DepositKind $kind): string
    {
        return match ($kind) {
            DepositKind::Cash => 'Готівка',
            DepositKind::Transfer => 'Переказ',
            DepositKind::Document => 'Документ',
        };
    }

    /** What lies with us: the sum, or the kind of the document (never its number). */
    public static function what(Deposit $deposit): string
    {
        return $deposit->kind === DepositKind::Document
            ? self::kind($deposit->kind).': '.$deposit->document_kind
            : self::kind($deposit->kind).' '.OrderCardPresenter::money($deposit->held_amount);
    }

    /** How a closed deposit ended; null while it is still held. */
    public static function outcome(Deposit $deposit): ?string
    {
        return match ($deposit->status) {
            DepositStatus::Returned => $deposit->kind === DepositKind::Document ? 'Документ повернуто' : 'Повернуто '.OrderCardPresenter::money($deposit->returned_amount),
            DepositStatus::PartiallyReturned, DepositStatus::Withheld => 'Повернуто '.OrderCardPresenter::money($deposit->returned_amount)
                .', утримано '.OrderCardPresenter::money($deposit->withheld_amount),
            default => null,
        };
    }
}
