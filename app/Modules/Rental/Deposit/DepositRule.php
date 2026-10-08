<?php

namespace App\Modules\Rental\Deposit;

/**
 * docs/tasks/P-149-deposit-rules.md: the deposit rule of the rental shop, as
 * values read from `rental_shop_settings` (never constants of the code).
 *
 * Legacy states it in `Calculator.html`: "full OR licence + half OR passport +
 * half". The half is the {@see self::$documentPercent} (50): leaving a document
 * lowers the money part, the document is not a form of payment. Confirmed by
 * the owner on 2026-10-08.
 */
final class DepositRule
{
    public const BASE_USED = 'used';

    public const BASE_NEW = 'new';

    /** @var array<string, string> */
    public const BASES = [
        self::BASE_USED => 'Ціна б/в-варіанта (правило легасі)',
        self::BASE_NEW => 'Ціна нового варіанта',
    ];

    /**
     * @param  list<string>  $documents  documents accepted to lower the money part
     * @param  list<string>  $forms  forms of the money part (cash, transfer)
     */
    public function __construct(
        public readonly string $base,
        public readonly int $documentPercent,
        public readonly array $documents,
        public readonly array $forms,
    ) {}

    /** The money part when a document is left: the stored share of the full amount. */
    public function withDocument(float $full): float
    {
        return self::moneyWithDocument($full, $this->documentPercent);
    }

    public static function moneyWithDocument(float $full, int $percent): float
    {
        return round(max(0.0, $full) * $percent / 100, 2);
    }
}
