<?php

namespace App\Modules\Orders\Actions;

use App\Modules\Rental\Deposit\DepositRule;

/**
 * docs/tasks/P-149-deposit-rules.md: an individual deposit of one order.
 *
 * A figure and a text, typed by a person and kept as typed. Nothing here is
 * computed or suggested: the cases differ, and the owner writes them by hand.
 * The two travel together; a figure with no text (or the other way round) is
 * refused, because a departure nobody can read the reason of is not worth the
 * name. Zero is a figure (a deposit waived), not an empty field.
 */
final class CustomDeposit
{
    public const NOTE_MAX = 2000;

    public readonly string $amount;

    public readonly string $note;

    public function __construct(null|string|int|float $amount, ?string $note)
    {
        $amount = trim((string) ($amount ?? ''));
        $note = trim((string) ($note ?? ''));

        if (! preg_match('/^\d+(\.\d{1,2})?$/', $amount)) {
            throw OrderEditRefused::badCustomDeposit();
        }
        if ($note === '' || mb_strlen($note) > self::NOTE_MAX) {
            throw OrderEditRefused::customDepositNote();
        }

        $this->amount = bcadd($amount, '0', 2);
        $this->note = $note;
    }

    /** @return array<string, mixed> the order's columns for this departure, or the cleared ones for none */
    public static function columns(?self $custom): array
    {
        return [
            'deposit_custom_amount' => $custom?->amount,
            'deposit_custom_note' => $custom?->note,
        ];
    }

    /**
     * The terms an order copies from the rule at the moment it is made.
     *
     * @return array<string, mixed>
     */
    public static function termsOf(DepositRule $rule): array
    {
        return [
            'deposit_document_percent' => $rule->documentPercent,
            'deposit_documents' => $rule->documents,
            'deposit_forms' => $rule->forms,
        ];
    }
}
