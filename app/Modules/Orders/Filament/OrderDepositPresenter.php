<?php

namespace App\Modules\Orders\Filament;

use App\Modules\Orders\Enums\OrderItemKind;
use App\Modules\Orders\Models\Order;
use App\Modules\Rental\Deposit\DepositRule;
use App\Modules\Rental\Deposit\DepositSets;
use App\Modules\Rental\Deposit\DepositWords;
use App\Modules\Rental\Enums\BookingStatus;
use App\Modules\Rental\Enums\DepositKind;
use App\Modules\Rental\Enums\DepositStatus;
use App\Modules\Rental\Models\Deposit;
use App\Modules\Rental\Models\RentalShopSetting;
use App\Modules\Rental\ShopTime;
use Illuminate\Support\Facades\Gate;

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
     *   unknown_lines: int, partial: bool,
     *   taken: list<array{id: int, what: string, status: string, held: bool, document: bool, kept: bool, doc: ?string, by: ?string, at: ?string, outcome: ?string, reason: ?string, unit: ?string, expected: ?string, partner: ?string}>,
     *   heading: array{state: string, label: ?string, text: string}, held_count: int,
     *   can_act: bool, issued: int, rental_total: int, can_take: bool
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

        $partners = DepositSets::partners($order->deposits);
        $taken = $order->deposits->sortBy('id')->map(fn (Deposit $d): array => [
            'id' => $d->id,
            'what' => DepositWords::what($d),
            'status' => DepositWords::status($d->status),
            'held' => $d->status === DepositStatus::Held,
            'document' => $d->kind === DepositKind::Document,
            'doc' => $d->kind === DepositKind::Document ? $d->document_kind : null,
            'kept' => in_array($d->status, [DepositStatus::PartiallyReturned, DepositStatus::Withheld], true),
            'by' => $d->heldBy?->name,
            'at' => ShopTime::format($d->held_at),
            'outcome' => DepositWords::outcome($d),
            'reason' => $d->withheld_reason,
            'unit' => $d->withheldFleetUnit?->inventory_no,
            'expected' => OrderCardPresenter::money($d->expected_amount),
            'partner' => isset($partners[$d->id]) ? DepositWords::what($partners[$d->id]) : null,
        ])->values()->all();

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
            // P-168: what the client actually left, apart from what the rule expects.
            'taken' => $taken,
            'heading' => self::heading($taken),
            'held_count' => count(array_filter($taken, fn (array $t): bool => $t['held'])),
            'can_act' => $order->legacy_id === null && Gate::allows('update', $order),
            // P-210: the same fact TakeDeposit tests (a booking at `issued` or `returned`), so the button
            // is offered exactly where the action will not refuse for that cause.
            'issued' => self::issuedCount($order),
            'rental_total' => $bookings->filter()->count(),
            'can_take' => self::issuedCount($order) > 0,
        ];
    }

    /**
     * P-270: the title of the block says what is on hand NOW, and when nothing is, how it ended; never
     * the list of what was once left (the table below keeps that history). Four states:
     *  - `none`: nothing was taken;
     *  - `held`: something is on hand, and that is the line (a part already given back is said after it);
     *  - `document`: the money has gone and only the document is with us, which is a lawful and common
     *    state and reads as that, not as a deposit of its own;
     *  - `closed`: all of it is back (or part of it kept), said in words, with no list.
     * The label "Що лишив клієнт" stays only where the client has really left something.
     *
     * @param  list<array{what: string, held: bool, document: bool, kept: bool, doc: ?string}>  $taken
     * @return array{state: string, label: ?string, text: string}
     */
    public static function heading(array $taken): array
    {
        if ($taken === []) {
            return ['state' => 'none', 'label' => __('Що лишив клієнт:'), 'text' => __('Заставу ще не взято.')];
        }

        $held = array_values(array_filter($taken, fn (array $t): bool => $t['held']));
        if ($held === []) {
            $kept = array_filter($taken, fn (array $t): bool => $t['kept']);

            return ['state' => 'closed', 'label' => null, 'text' => $kept === []
                ? __('Заставу закрито: усе повернуто, на руках нічого немає.')
                : __('Заставу закрито: частину утримано, на руках нічого немає.')];
        }

        $names = implode(', ', array_column($held, 'what'));
        $heldDocuments = count(array_filter($held, fn (array $t): bool => $t['document']));
        if ($heldDocuments === count($held)) {
            return ['state' => 'document', 'label' => null, 'text' => __('На руках лишився лише документ: :docs. Грошей на руках немає.', ['docs' => implode(', ', array_column($held, 'doc'))])];
        }

        $documentGivenBack = $heldDocuments === 0 && count(array_filter($taken, fn (array $t): bool => $t['document'])) > 0;

        return ['state' => 'held', 'label' => __('Що лишив клієнт:'), 'text' => $names.($documentGivenBack ? ' '.__('(документ уже повернуто)') : '')];
    }

    /** P-210: how many rental positions have really left the shop (booking at issued or returned). Not the order's status. */
    public static function issuedCount(Order $order): int
    {
        return $order->items
            ->where('kind', OrderItemKind::Rental)
            ->filter(fn ($item) => $item->rentalBooking !== null
                && in_array($item->rentalBooking->status, [BookingStatus::Issued, BookingStatus::Returned], true))
            ->count();
    }

    /** P-210: the words for the order card, beside the status. */
    public static function issuedLine(Order $order): ?string
    {
        $total = $order->items->where('kind', OrderItemKind::Rental)->filter(fn ($item) => $item->rentalBooking !== null)->count();
        if ($total === 0) {
            return null;
        }
        $issued = self::issuedCount($order);

        return __('Видано речей: :issued з :total', ['issued' => $issued, 'total' => $total]).($issued === 0 ? __('. Речі ще на полиці: статус замовлення їх не видає') : '');
    }

    /** The marker the list shows next to an order that departs from the rule; null otherwise. */
    public static function listMark(Order $order): ?string
    {
        return $order->deposit_custom_note === null ? null : __('індивід. застава');
    }

    /**
     * The form's block. On the create form: today's rule applied to the lines as
     * typed. On the edit form (P-152, `$orderId`): saved lines count at the deposit
     * WRITTEN in their bookings, new and changed lines at today's rule, and the
     * percent, documents and forms are the order's own copied terms when it has
     * them. `today_full` is what today's rule would give for the same lines; it is
     * present only when it differs from `full`, so a divergence is seen, not merged.
     *
     * @param  list<array{deposit_raw?: ?float, deposit_today_raw?: ?float}>  $lines  results of {@see OrderFormPresenter::line()}
     * @return array{full: ?string, with_document: ?string, today_full: ?string, percent: int, documents: list<string>, forms: list<string>, own_terms: bool}
     */
    public static function preview(array $lines, ?int $orderId = null): array
    {
        $rule = RentalShopSetting::current()->depositRule();
        $order = $orderId === null ? null : Order::query()->find($orderId);
        $own = $order !== null && $order->deposit_document_percent !== null;

        $amounts = array_filter(array_map(fn (array $l): ?float => $l['deposit_raw'] ?? null, $lines), fn ($a) => $a !== null);
        $full = $amounts === [] ? null : round(array_sum($amounts), 2);

        $todays = array_filter(array_map(fn (array $l): ?float => $l['deposit_today_raw'] ?? ($l['deposit_raw'] ?? null), $lines), fn ($a) => $a !== null);
        $todayFull = $todays === [] ? null : round(array_sum($todays), 2);

        $percent = $own ? (int) $order->deposit_document_percent : $rule->documentPercent;

        return [
            'full' => $full === null ? null : OrderCardPresenter::money($full),
            'with_document' => $full === null ? null : OrderCardPresenter::money(DepositRule::moneyWithDocument($full, $percent)),
            'today_full' => ($orderId !== null && $todayFull !== $full) ? (OrderCardPresenter::money($todayFull) ?? __('невідомо')) : null,
            'percent' => $percent,
            'documents' => $own ? array_values((array) $order->deposit_documents) : $rule->documents,
            'forms' => $own ? array_values((array) $order->deposit_forms) : $rule->forms,
            'own_terms' => $own,
        ];
    }
}
