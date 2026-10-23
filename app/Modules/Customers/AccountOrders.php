<?php

namespace App\Modules\Customers;

use App\Modules\Customers\Models\CustomerAccount;
use App\Modules\Orders\Enums\OrderItemKind;
use App\Modules\Orders\Labels\MoneyLabel;
use App\Modules\Orders\Labels\OrderStatusLabels;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Numbering\OrderNumber;
use App\Modules\Rental\Enums\BookingStatus;

/**
 * P-424 / ADR 0036: what the signed-in buyer's cabinet may read about orders. READ ONLY: nothing here saves,
 * and no route of the cabinet is anything but GET.
 *
 * WHOSE: the orders of the client rows the account owns (`customer_account_client`, P-423/P-425) AND the orders the
 * account placed (`placed_by_account_id`, P-428), and of no one else. {@see self::find()} answers null for an order of another client exactly as for one that does not exist,
 * so a number typed into the address opens nobody's but the buyer's own. Old history is not handed over here:
 * that is the claim by phone (P-426), which fills the same link.
 *
 * WHAT: the page prints ONLY the fields below, so this array is the list of what is shown (a test holds it).
 * Left out on purpose: the journal of events, the manager's comment, the lost-demand notes, the reason of a
 * discount, who took a deposit and why a part was kept, the notices to the buyer, delivery.
 *
 * SUMS ARE NOT RECALCULATED: the total, a line's sum and a line's deposit are the stored decimals shown in
 * whole hryvnias (the owner's rule, P-93 `MoneyLabel`). The order reads its OWN recorded deposit terms
 * (P-149), never today's settings; an order from before the terms were recorded says so instead of guessing.
 * The deposit total is the plain sum of the lines' recorded deposits, given only when every line has one.
 *
 * DATES ARE DATES: `d.m.Y`, from the `date` columns, never "in N days" (that depends on a clock and a zone).
 * The status is the caption of `order_status_labels` in the page's language ({@see OrderStatusLabels}).
 *
 * P-434, THE NUMBER: a provisional number is NOT given to the page ({@see OrderNumber::isProvisional()}, the one place
 * that knows the boundary; this class has no definition of its own). The page then prints its existing "order without a
 * number" line, as it already does for an order that has none. Why this and not a caveat or a second, stable mark:
 *  - the rule is written in words by P-217: "it will change at the cutover, do not promise it to the client";
 *  - the letter (P-376 `CustomerLetter`) and the page "done" (P-342) already follow it by printing NO number, so the cabinet
 *    joins them rather than inventing a third behaviour; the admin keeps the number WITH its mark, the manager needs it;
 *  - a caveat beside the number is still a number the client can remember and quote by phone, and the next owner of
 *    that number is another order; a separate stable mark would be a new numbering, which is the cutover's business;
 *  - the branch exists (13 orders of ours have no number at all), nothing new is designed.
 * Imported numbers (< 100 000) are legacy ids and stay: the cutover renumbering counts from the largest migrated one (P-99).
 */
final class AccountOrders
{
    /** @return list<array<string, mixed>> newest first */
    public static function listFor(CustomerAccount $account): array
    {
        return Order::query()
            ->where(fn ($q) => self::theirs($q, $account))
            ->with(['items.rentalBooking'])
            ->orderByDesc('created_at')->orderByDesc('id')
            ->get()
            ->map(fn (Order $order): array => self::row($order))
            ->all();
    }

    /** @return array<string, mixed>|null null: no such order, or it is not the buyer's - the same answer for both */
    public static function find(CustomerAccount $account, int $id): ?array
    {
        $order = Order::query()
            ->whereKey($id)
            ->where(fn ($q) => self::theirs($q, $account))
            ->with(['items.rentalBooking'])
            ->first();

        return $order === null ? null : self::row($order) + self::detail($order);
    }

    /**
     * P-428: ONE condition, two ways in: the order of a client row the account owns, OR an order the account placed
     * (a number typed for someone else leaves a free row, P-428). OR inside one query, so an order that fits both
     * is one row of the list, never two.
     */
    private static function theirs($query, CustomerAccount $account): void
    {
        $query->whereIn('customer_id', $account->clients()->select('clients.id'))
            ->orWhere('placed_by_account_id', $account->getKey());
    }

    /** @return array<string, mixed> */
    private static function row(Order $order): array
    {
        $bookings = $order->items->where('kind', OrderItemKind::Rental)->map(fn ($item) => $item->rentalBooking)->filter()
            ->reject(fn ($b) => $b->status === BookingStatus::Cancelled);

        return [
            'id' => $order->id,
            'number' => OrderNumber::isProvisional($order->number) ? null : OrderNumber::format($order->number),
            'status' => app(OrderStatusLabels::class)->label($order->status),
            'from' => self::date($bookings->min('date_from')),
            'to' => self::date($bookings->max('date_to')),
            'total' => MoneyLabel::whole($order->total_amount),
        ];
    }

    /** @return array<string, mixed> */
    private static function detail(Order $order): array
    {
        $lines = $order->items->map(function ($item): array {
            $booking = $item->kind === OrderItemKind::Rental ? $item->rentalBooking : null;

            return [
                'name' => (string) $item->name_snapshot,
                'quantity' => rtrim(rtrim(number_format((float) $item->quantity, 3, '.', ''), '0'), '.'),
                'sum' => MoneyLabel::whole($item->total_price),
                'rental' => $booking !== null,
                'cancelled' => $booking?->status === BookingStatus::Cancelled,
                'from' => self::date($booking?->date_from),
                'to' => self::date($booking?->date_to),
                'deposit' => $booking === null ? null : MoneyLabel::whole($booking->deposit_amount),
            ];
        })->values()->all();

        $rental = $order->items->where('kind', OrderItemKind::Rental)->map(fn ($item) => $item->rentalBooking)->filter()
            ->reject(fn ($b) => $b->status === BookingStatus::Cancelled);
        $allKnown = $rental->isNotEmpty() && $rental->every(fn ($b) => $b->deposit_amount !== null);
        $recorded = $order->deposit_document_percent !== null;

        return [
            'lines' => $lines,
            'deposit' => [
                'has_rental' => $rental->isNotEmpty(),
                'total' => $allKnown && $rental->count() > 1 ? MoneyLabel::whole($rental->sum(fn ($b) => (float) $b->deposit_amount)) : null,
                'recorded' => $recorded,
                'percent' => $recorded ? (int) $order->deposit_document_percent : null,
                'documents' => $recorded ? array_values(array_map('strval', (array) $order->deposit_documents)) : [],
                'forms' => $recorded ? array_values(array_map('strval', (array) $order->deposit_forms)) : [],
                'custom' => $order->deposit_custom_note === null ? null : [
                    'amount' => MoneyLabel::whole($order->deposit_custom_amount),
                    'note' => (string) $order->deposit_custom_note,
                ],
            ],
        ];
    }

    private static function date(mixed $date): ?string
    {
        return $date === null ? null : $date->format('d.m.Y');
    }
}
