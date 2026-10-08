<?php

namespace App\Modules\Orders\Filament;

use App\Modules\Orders\Enums\OrderItemKind;
use App\Modules\Orders\Models\Order;
use App\Modules\Rental\Deposit\DepositRule;
use App\Modules\Rental\Models\RentalShopSetting;

/**
 * docs/tasks/P-149-deposit-rules.md: what the card and the form say about the
 * deposit of an order. Words and sums only; the rule itself is
 * {@see DepositRule} and the per-line amounts are written by the actions.
 *
 * The card reads the order's OWN copied terms and its lines' stored amounts,
 * never today's settings: an order is not recalculated when the rule changes.
 * Needs `items.rentalBooking` loaded (the card loads it; no query here).
 *
 * Three things the card must tell apart, because they are different facts:
 *  - terms recorded: the sums and the documents are the order's;
 *  - terms not recorded (migrated, or made before P-149): only what legacy
 *    stored is shown, and the rule is said not to be known, not guessed;
 *  - an individual deposit: a figure and a text a person typed, shown apart,
 *    with what the rule would have given beside it.
 */
final class OrderDepositPresenter
{
    public const NO_RENTAL_LINES = 'У замовленні немає позицій прокату: застави немає.';

    public const TERMS_NOT_RECORDED = 'Правило застави для цього замовлення не записане: його створено до того, як правило зʼявилося в налаштуваннях (або перенесено зі старої системи). Умови заднім числом не відновлюємо.';

    public const SOME_UNKNOWN = 'Для частини позицій суми застави немає, тому повна сума нижче неповна.';

    /**
     * @return array{
     *   has_lines: bool, recorded: bool, custom: ?array{amount: string, note: string},
     *   full: ?string, with_document: ?string, percent: ?int, documents: list<string>, forms: list<string>,
     *   unknown_lines: int, partial: bool
     * }
     */
    public static function card(Order $order): array
    {
        $bookings = $order->items
            ->where('kind', OrderItemKind::Rental)
            ->map(fn ($item) => $item->rentalBooking)
            ->values();

        $known = $bookings->filter(fn ($b) => $b !== null && $b->deposit_amount !== null);
        $unknown = $bookings->count() - $known->count();
        $full = $known->isEmpty() ? null : round((float) $known->sum(fn ($b) => (float) $b->deposit_amount), 2);

        $percent = $order->deposit_document_percent;
        $recorded = $percent !== null;

        return [
            'has_lines' => $bookings->isNotEmpty(),
            'recorded' => $recorded,
            'custom' => $order->deposit_custom_note === null ? null : [
                'amount' => (string) OrderCardPresenter::money($order->deposit_custom_amount),
                'note' => $order->deposit_custom_note,
            ],
            'full' => $full === null ? null : OrderCardPresenter::money($full),
            'with_document' => ($full === null || ! $recorded) ? null : OrderCardPresenter::money(DepositRule::moneyWithDocument($full, (int) $percent)),
            'percent' => $recorded ? (int) $percent : null,
            'documents' => $recorded ? array_values((array) $order->deposit_documents) : [],
            'forms' => $recorded ? array_values((array) $order->deposit_forms) : [],
            'unknown_lines' => $unknown,
            'partial' => $unknown > 0 && $full !== null,
        ];
    }

    /** The marker the list shows next to an order that departs from the rule; null otherwise. */
    public static function listMark(Order $order): ?string
    {
        return $order->deposit_custom_note === null ? null : 'індивід. застава';
    }

    /**
     * The form's block: today's rule applied to the lines as typed.
     *
     * @param  list<array{deposit_raw?: ?float}>  $lines  results of {@see OrderFormPresenter::line()}
     * @return array{full: ?string, with_document: ?string, percent: int, documents: list<string>, forms: list<string>}
     */
    public static function preview(array $lines): array
    {
        $rule = RentalShopSetting::current()->depositRule();

        $amounts = array_filter(array_map(fn (array $l): ?float => $l['deposit_raw'] ?? null, $lines), fn ($a) => $a !== null);
        $full = $amounts === [] ? null : round(array_sum($amounts), 2);

        return [
            'full' => $full === null ? null : OrderCardPresenter::money($full),
            'with_document' => $full === null ? null : OrderCardPresenter::money($rule->withDocument($full)),
            'percent' => $rule->documentPercent,
            'documents' => $rule->documents,
            'forms' => $rule->forms,
        ];
    }
}
