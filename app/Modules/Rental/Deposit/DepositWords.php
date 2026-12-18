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
    public static function status(DepositStatus $status, ?string $locale = null): string
    {
        return match ($status) {
            DepositStatus::Expected => __('Очікується', [], $locale),
            DepositStatus::Held => __('На руках', [], $locale),
            DepositStatus::Returned => __('Повернуто', [], $locale),
            DepositStatus::PartiallyReturned => __('Повернуто частково', [], $locale),
            DepositStatus::Withheld => __('Утримано', [], $locale),
        };
    }

    public static function kind(DepositKind $kind, ?string $locale = null): string
    {
        return match ($kind) {
            DepositKind::Cash => __('Готівка', [], $locale),
            DepositKind::Transfer => __('Переказ', [], $locale),
            DepositKind::Document => __('Документ', [], $locale),
        };
    }

    /** What lies with us: the sum, or the kind of the document (never its number). */
    public static function what(Deposit $deposit, ?string $locale = null): string
    {
        return $deposit->kind === DepositKind::Document
            ? self::kind($deposit->kind, $locale).': '.$deposit->document_kind
            : self::kind($deposit->kind, $locale).' '.OrderCardPresenter::money($deposit->held_amount);
    }

    /** How a closed deposit ended; null while it is still held. */
    public static function outcome(Deposit $deposit, ?string $locale = null): ?string
    {
        return match ($deposit->status) {
            DepositStatus::Returned => $deposit->kind === DepositKind::Document ? __('Документ повернуто', [], $locale) : __('Повернуто', [], $locale).' '.OrderCardPresenter::money($deposit->returned_amount),
            DepositStatus::PartiallyReturned, DepositStatus::Withheld => __('Повернуто', [], $locale).' '.OrderCardPresenter::money($deposit->returned_amount)
                .', '.__('утримано', [], $locale).' '.OrderCardPresenter::money($deposit->withheld_amount),
            default => null,
        };
    }
}
