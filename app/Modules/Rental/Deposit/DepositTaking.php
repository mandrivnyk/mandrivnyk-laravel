<?php

namespace App\Modules\Rental\Deposit;

use App\Modules\Rental\Actions\TakeOrderDeposit;
use App\Modules\Rental\Enums\DepositKind;

/**
 * P-270: what the manager chooses when the client leaves a deposit. It is a choice on the form, not a
 * kind in the database: the stored kinds stay cash, transfer and document (ADR 0015), and money plus a
 * document is two rows written together ({@see TakeOrderDeposit}).
 *
 * There is no "document only" here, by the owner's answer of 2026-10-13: a document alone is only the
 * state that is left when the money has gone back.
 */
enum DepositTaking: string
{
    case Cash = 'cash';
    case Transfer = 'transfer';
    case CashAndDocument = 'cash_document';
    case TransferAndDocument = 'transfer_document';

    public function money(): DepositKind
    {
        return match ($this) {
            self::Cash, self::CashAndDocument => DepositKind::Cash,
            self::Transfer, self::TransferAndDocument => DepositKind::Transfer,
        };
    }

    public function withDocument(): bool
    {
        return $this === self::CashAndDocument || $this === self::TransferAndDocument;
    }

    public function label(): string
    {
        return match ($this) {
            self::Cash => 'Готівка (повна сума)',
            self::Transfer => 'Переказ (повна сума)',
            self::CashAndDocument => 'Готівка + документ (сума з документом)',
            self::TransferAndDocument => 'Переказ + документ (сума з документом)',
        };
    }

    /** @return array<string, string> value => label, for the select */
    public static function options(): array
    {
        return collect(self::cases())->mapWithKeys(fn (self $t): array => [$t->value => $t->label()])->all();
    }
}
