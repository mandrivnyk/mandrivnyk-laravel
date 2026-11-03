<?php

namespace App\Modules\Orders\Actions;

use App\Modules\Customers\AccountClients;
use App\Modules\Customers\Models\CustomerAccount;
use App\Modules\Orders\Enums\OrderChannel;
use App\Modules\Orders\Enums\OrderEventType;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Messaging\NoticeLedger;
use App\Modules\Orders\Messaging\OrderMoment;
use App\Modules\Orders\Messaging\OrderNotifier;
use App\Modules\Orders\Models\OrderEvent;
use App\Modules\Orders\Numbering\OrderNumber;
use App\Modules\Rental\Availability\LostDemand;
use App\Modules\Rental\Models\RentalBooking;
use Illuminate\Support\Facades\DB;

use function Illuminate\Support\defer;

/**
 * P-342: what the storefront's checkout does when the visitor presses "send the request". It is NOT a
 * second way to make an order: the order, its bookings, its items and its `create` event are written
 * by {@see CreateOrder}, the very action the manager's form calls, with three things said: no actor
 * (the visitor is no user), the `site` channel (the only channel an actor-less order may have), and the
 * status `request` - so every booking is a request of strength 0 that holds nothing (ADR 0010).
 *
 * Nothing is refused for availability, ever: no date and no quantity is checked here. What follows the
 * write is the manager's side of ADR 0010, done by the system in the same transaction:
 *  - a line that meets another live booking is written down as lost demand ({@see LostDemand}), with
 *    no actor - the same trigger as the button on the manager's form (a shown collision);
 *  - for every such line the manager gets a conclusion ({@see RequestConclusion}) as an event of the
 *    order, `comment` with no actor, which the card's journal shows as the site's. The visitor is told
 *    none of this.
 *
 * P-425: with an `$account` (a signed-in buyer) the order is put on a client row the account owns instead of a fresh
 * row each time; the rule, including another number typed, is written in {@see AccountClients}.
 *
 * P-376: the request is also TOLD, after the write is committed: the buyer gets a letter and the manager a
 * Telegram message ({@see OrderNotifier}). The language of the page it was placed from is recorded on the order
 * (`orders.locale`, the application's locale, which the storefront sets from the URL prefix), and the letter is
 * written in it. A channel that fails costs the request nothing (ADR 0010): the notifier does not throw.
 */
final class PlaceSiteRequest
{
    public function __construct(
        private readonly CreateOrder $create = new CreateOrder,
        private readonly LostDemand $lostDemand = new LostDemand,
        private readonly RequestConclusion $conclusion = new RequestConclusion,
        private readonly ?OrderNotifier $notify = null,
    ) {}

    /**
     * @param  array{name: string, phone: string, email?: ?string}  $contact
     * @param  list<array{product_id: int|string, date_from: string, date_to: string, quantity: int|string}>  $lines
     * @param  list<int>  $saleVariantIds  P-447: pieces to buy, see {@see CreateOrder}; a request may be these alone
     * @param  array<int, int>  $saleQuantities  P-614: how many of each NEW thing; a used piece is always one
     */
    public function __invoke(array $contact, array $lines, DeliveryCorrection $delivery, ?string $comment, ?CustomerAccount $account = null, array $saleVariantIds = [], array $saleQuantities = []): CreatedOrder
    {
        $locale = OrderNotifier::known(app()->getLocale());
        $placed = DB::transaction(function () use ($contact, $lines, $delivery, $comment, $account, $locale, $saleVariantIds, $saleQuantities): CreatedOrder {
            // P-449: before anything is read, see OrderNumber::holdTheCounter(). Six visitors at once were 10 orders and 50 errors.
            OrderNumber::holdTheCounter();

            // P-425: a guest: as before, a new client row for the order. A signed-in buyer: see forAccount().
            $created = $account === null
                ? ($this->create)(null, null, $contact, $lines, OrderStatus::Request, null, OrderChannel::Site, $delivery, $comment, $locale, $saleVariantIds, $saleQuantities)
                : $this->forAccount($account, $contact, $lines, $delivery, $comment, $locale, $saleVariantIds, $saleQuantities);
            $order = $created->order;
            // P-382: the telling is promised with the order; a promise nobody settles is "not tried".
            NoticeLedger::promise($order, OrderMoment::Created);

            foreach (RentalBooking::query()->where('order_id', $order->id)->orderBy('id')->get() as $i => $booking) {
                if ($created->conflictsByLine[$i]->isEmpty()) {
                    continue;
                }

                $this->lostDemand->record(null, $booking->product, $booking->date_from, $booking->date_to, (int) $booking->quantity, $order->id);

                $sentence = $this->conclusion->sentence($booking, $order->id);
                if ($sentence !== null) {
                    OrderEvent::create([
                        'order_id' => $order->id,
                        'type' => OrderEventType::Comment,
                        'actor_id' => null,
                        'note' => $sentence,
                        'occurred_at' => now(),
                    ]);
                }
            }

            return $created;
        });

        // P-376: after the response, not in it - two foreign services at 5 s each must not keep the buyer waiting.
        // always: the order is already committed, so a response that breaks must not also lose the telling.
        $notify = $this->notify ?? app(OrderNotifier::class);
        defer(fn () => $notify($placed->order, OrderMoment::Created), always: true);

        return $placed;
    }

    /**
     * P-425: the order of a signed-in buyer lands on a client row its own earlier order stands on, else on a new free row
     * (P-429; {@see AccountClients} holds the rule). Nothing is linked to the account here. Locking the account row keeps two orders at once from making two rows.
     *
     * @param  array{name: string, phone: string, email?: ?string}  $contact
     * @param  list<array{product_id: int|string, date_from: string, date_to: string, quantity: int|string}>  $lines
     */
    private function forAccount(CustomerAccount $account, array $contact, array $lines, DeliveryCorrection $delivery, ?string $comment, string $locale, array $saleVariantIds = [], array $saleQuantities = []): CreatedOrder
    {
        CustomerAccount::query()->whereKey($account->getKey())->lockForUpdate()->first();
        $clientId = AccountClients::placedOnByPhone($account, (string) ($contact['phone'] ?? ''));

        $created = ($this->create)(null, $clientId, $clientId === null ? $contact : null, $lines, OrderStatus::Request, null, OrderChannel::Site, $delivery, $comment, $locale, $saleVariantIds, $saleQuantities);
        $created->order->update(['placed_by_account_id' => $account->getKey()]);

        return $created;
    }
}
