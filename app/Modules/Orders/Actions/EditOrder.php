<?php

namespace App\Modules\Orders\Actions;

use App\Models\User;
use App\Modules\Customers\ClientJournal;
use App\Modules\Customers\Etl\PhoneKey;
use App\Modules\Customers\Models\Client;
use App\Modules\Orders\Enums\DeliveryMethod;
use App\Modules\Orders\Enums\DiscountReason;
use App\Modules\Orders\Enums\OrderChannel;
use App\Modules\Orders\Enums\OrderEventType;
use App\Modules\Orders\Enums\OrderItemKind;
use App\Modules\Orders\Exceptions\ImportedOrderIsReadOnly;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderEvent;
use App\Modules\Orders\Models\OrderItem;
use App\Modules\Rental\Availability\BookingConflicts;
use App\Modules\Rental\Deposit\DepositRule;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\RentalBooking;
use App\Modules\Rental\Models\RentalShopSetting;
use App\Modules\Rental\Pricing\RentalQuote;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * P-132: a manager corrects an order of ours (no `legacy_id`) instead of
 * creating a new one beside it. One operation, one transaction: lines, client,
 * discount and the `edit` event with the actor, or nothing.
 *
 * Money is never typed in: a line that is new or whose product, dates or
 * quantity changed is priced again by {@see OrderLineParser} (that is
 * {@see RentalQuote}, the one {@see CreateOrder}
 * uses). A line left as it was keeps the price it was stored with: a tariff
 * changed since then must not move the sum of an order nobody touched.
 * `orders.total_amount` is rewritten as the sum of the items' `total_price`
 * less the discount ({@see OrderTotal}, P-199: what the client pays, as in the
 * imported orders); the discount stays its own column too. Shipping is not in it.
 *
 * Lines are the whole list: `['item_id' => ?int, product_id, date_from,
 * date_to, quantity]`. A line with `item_id` is that existing rental item; one
 * without is new; an existing rental item not named is removed together with
 * its booking. At least one line must remain. Nothing is refused for
 * availability (ADR 0010): conflicts of every added or changed line are looked
 * up after the write and returned.
 *
 * Client: `$replaceClientId` points the order at another existing client;
 * `$correctClient` (`['name', 'phone']`) fixes the current one in place, and
 * is refused for a client that came from legacy (ADR 0029, the next client
 * import would put the old values back). Not both. P-278: a correction also leaves a line in the
 * journal of the CLIENT (old value, new value, this order), beside the word in this order's journal;
 * replacing the client writes nothing there.
 *
 * Discount: an amount above zero needs a {@see DiscountReason}; a zero amount
 * stores no reason. Refused here, not only by the form.
 *
 * A booking with fleet history is refused, not edited (see refuseIfInFleet).
 *
 * P-149, the deposit: a line left as it was keeps its `deposit_amount` (as it
 * keeps its price); a new or changed line gets the one the rule gives today. The
 * order's copied terms are never rewritten from the settings, except when the
 * order has none yet (made before P-149) and a line is being priced: then it
 * takes today's, once. `$customDeposit` is the individual deposit as the form
 * holds it: `null` means "none", so an existing one is cleared; a different
 * figure or text is a change named `deposit` in the journal.
 *
 * Never touched: `orders.status` (that is {@see TransitionOrder}; `Order`
 * would throw), `deposits`, fleet units and occupancies, delivery beyond what `$delivery` names (P-269), the
 * bookings' statuses. A save that changes
 * nothing writes nothing, not even an event.
 */
final class EditOrder
{
    public function __construct(private readonly BookingConflicts $conflicts = new BookingConflicts) {}

    /**
     * @param  list<array<string, mixed>>  $lines
     * @param  array{name?: ?string, phone?: ?string}|null  $correctClient
     */
    public function __invoke(
        User $actor,
        Order $order,
        array $lines,
        ?int $replaceClientId = null,
        ?array $correctClient = null,
        null|string|int|float $discountAmount = null,
        null|string|DiscountReason $discountReason = null,
        ?CustomDeposit $customDeposit = null,
        ?ChannelCorrection $channel = null,
        ?DeliveryCorrection $delivery = null,
    ): EditedOrder {
        if (! $actor->exists) {
            throw new InvalidArgumentException('Editing an order needs a stored actor.');
        }
        if (! $order->exists) {
            throw new InvalidArgumentException('Only a stored order can be edited.');
        }

        $rule = RentalShopSetting::current()->depositRule();

        return DB::transaction(function () use ($actor, $order, $lines, $replaceClientId, $correctClient, $discountAmount, $discountReason, $customDeposit, $channel, $delivery, $rule): EditedOrder {
            // Read from the locked row, not from the caller's model (as TransitionOrder does).
            $current = Order::query()->lockForUpdate()->findOrFail($order->getKey());

            if ($current->legacy_id !== null) {
                throw ImportedOrderIsReadOnly::forEdit();
            }
            if ($lines === []) {
                throw OrderEditRefused::noLines();
            }
            if ($replaceClientId !== null && $correctClient !== null) {
                throw OrderEditRefused::clientChoice();
            }

            [$amount, $reason] = $this->discount($discountAmount, $discountReason);

            $changes = [];
            if ($this->writeClient($actor, $current, $replaceClientId, $correctClient)) {
                $changes[] = 'client';
            }
            [$linesChanged, $touched] = $this->writeLines($current, array_values($lines), $rule);
            if ($linesChanged) {
                $changes[] = 'lines';
            }
            if (bccomp((string) $current->discount_amount, $amount, 4) !== 0 || $current->discount_reason !== $reason) {
                $current->discount_amount = $amount;
                $current->discount_reason = $reason;
                $changes[] = 'discount';
            }

            if ($this->writeCustomDeposit($current, $customDeposit)) {
                $changes[] = 'deposit';
            }

            $channelNote = $this->writeChannel($current, $channel);
            if ($channelNote !== null) {
                $changes[] = 'channel';
            }

            $deliveryNote = $this->writeDelivery($current, $delivery);
            if ($deliveryNote !== null) {
                $changes[] = 'delivery';
            }

            if ($changes === []) {
                $order->setRawAttributes($current->getAttributes(), true);

                return new EditedOrder($order, [], []);
            }

            $total = '0';
            foreach (OrderItem::query()->where('order_id', $current->id)->get() as $item) {
                $total = bcadd($total, (string) $item->total_price, 4);
            }
            OrderDiscountLimit::assertWithin($total, (string) $current->discount_amount);
            OrderTotal::set($current, OrderTotal::payable($total, (string) $current->discount_amount), 'Редагування замовлення');

            OrderEvent::create([
                'order_id' => $current->id,
                'type' => OrderEventType::Edit,
                'actor_id' => $actor->id,
                'from_status' => null,
                'to_status' => null,
                'occurred_at' => now(),
                'note' => implode('; ', array_map(fn (string $c): string => match ($c) {
                    'channel' => (string) $channelNote,
                    'delivery' => (string) $deliveryNote,
                    default => self::CHANGE_WORDS[$c],
                }, $changes)),
            ]);

            $found = array_map(
                fn (array $line): Collection => $this->conflicts->find($line['product']->id, $line['from'], $line['to'], $current->id),
                $touched,
            );

            $order->setRawAttributes($current->fresh()->getAttributes(), true);

            return new EditedOrder($order, $changes, array_values($found));
        });
    }

    /** What the journal's note says; the screen reads the same words. */
    public const CHANGE_WORDS = [
        'client' => 'клієнт',
        'lines' => 'позиції',
        'discount' => 'знижка',
        'deposit' => 'застава',
        'channel' => 'канал',
        'delivery' => 'доставка',
    ];

    /** @return array{0: string, 1: ?DiscountReason} */
    private function discount(null|string|int|float $amount, null|string|DiscountReason $reason): array
    {
        $amount = trim((string) ($amount ?? ''));
        $amount = $amount === '' ? '0' : $amount;
        if (! preg_match('/^\d+(\.\d{1,4})?$/', $amount)) {
            throw OrderEditRefused::badDiscount();
        }
        $amount = bcadd($amount, '0', 4);

        if (bccomp($amount, '0', 4) === 0) {
            return [$amount, null];
        }

        if ($reason === null || $reason === '') {
            throw OrderEditRefused::discountWithoutReason();
        }
        $reason = $reason instanceof DiscountReason ? $reason : DiscountReason::tryFrom($reason);
        if ($reason === null) {
            throw OrderEditRefused::unknownReason();
        }

        return [$amount, $reason];
    }

    /**
     * P-223: the channel is a fact about the past, so a correction names both words in the
     * journal's note ("канал: Телефон → Особисто"; "—" is not known). The bookings carry the
     * same value (CreateOrder, P-221) and are kept in step. Returns the note, or null when
     * nothing was asked or nothing differs. No new event type: it is a correction of the
     * order, which is what `edit` already says.
     */
    private function writeChannel(Order $order, ?ChannelCorrection $channel): ?string
    {
        if ($channel === null || $order->channel === $channel->to) {
            return null;
        }

        $was = $order->channel;
        $order->channel = $channel->to;
        RentalBooking::query()->where('order_id', $order->id)->update(['channel' => $channel->to?->value]);

        return self::CHANGE_WORDS['channel'].': '.OrderChannel::labelOf($was).' → '.OrderChannel::labelOf($channel->to);
    }

    /**
     * P-269: delivery is a fact of this order (P-70), written by hand; no carrier is asked. The note
     * names both states in words ("доставка: не вказано → Відділення Нової Пошти, Київ, ..."),
     * because "delivery changed" tells the next reader nothing. Returns null when nothing was
     * asked or the stored columns already are what the form says. `shipping_amount` is not
     * touched here and is not in the total (see {@see OrderTotal}).
     */
    private function writeDelivery(Order $order, ?DeliveryCorrection $delivery): ?string
    {
        if ($delivery === null) {
            return null;
        }

        $to = $delivery->columns();
        $was = self::deliveryWords($order->delivery_method?->value, [
            'delivery_city' => $order->delivery_city,
            'delivery_branch_name' => $order->delivery_branch_name,
            'delivery_branch_address' => $order->delivery_branch_address,
            'delivery_address' => $order->delivery_address,
        ]);
        $now = self::deliveryWords($to['delivery_method'], $to);

        // P-368: a hand edit says nothing of the carrier's keys. A key still belongs to the text it was picked with, so it
        // stays while that text (the city for the city's key, the branch name for the branch's) is unchanged, else it goes.
        if (! $delivery->saysRefs()) {
            $kept = $to['delivery_method'] === DeliveryMethod::NovaPoshtaBranch->value;
            $to['delivery_city_ref'] = $kept && $order->delivery_city === $to['delivery_city'] ? $order->delivery_city_ref : null;
            $to['delivery_branch_ref'] = $kept && $order->delivery_branch_name === $to['delivery_branch_name'] ? $order->delivery_branch_ref : null;
        }

        if ($was === $now && $order->delivery_method?->value === $to['delivery_method']) {
            return null;
        }

        $order->forceFill($to);

        return self::CHANGE_WORDS['delivery'].': '.$was.' → '.$now;
    }

    /** @param  array<string, ?string>  $columns */
    private static function deliveryWords(?string $method, array $columns): string
    {
        if ($method === null) {
            return 'не вказано';
        }

        $parts = array_merge(
            [DeliveryMethod::from($method)->label()],
            array_values(array_filter(array_map(fn (string $c): ?string => $columns[$c] ?? null, DeliveryCorrection::COLUMNS), fn ($v) => filled($v))),
        );

        return implode(', ', $parts);
    }

    private function writeCustomDeposit(Order $order, ?CustomDeposit $custom): bool
    {
        $amount = $order->deposit_custom_amount;
        $same = $custom === null
            ? ($amount === null && $order->deposit_custom_note === null)
            : ($amount !== null && bccomp((string) $amount, $custom->amount, 2) === 0 && $order->deposit_custom_note === $custom->note);
        if ($same) {
            return false;
        }

        foreach (CustomDeposit::columns($custom) as $column => $value) {
            $order->{$column} = $value;
        }

        return true;
    }

    private function writeClient(User $actor, Order $order, ?int $replaceClientId, ?array $correct): bool
    {
        if ($replaceClientId !== null) {
            $client = Client::query()->findOrFail($replaceClientId);
            if ($client->id === $order->customer_id) {
                return false;
            }
            $order->customer_id = $client->id;

            return true;
        }

        if ($correct === null) {
            return false;
        }

        $name = trim((string) ($correct['name'] ?? ''));
        $phone = trim((string) ($correct['phone'] ?? ''));
        if ($name === '' || $phone === '') {
            throw OrderEditRefused::clientNeedsNameAndPhone();
        }

        $client = Client::query()->findOrFail($order->customer_id);
        if ($client->name === $name && $client->phone === $phone) {
            return false;
        }
        if ($client->legacyLinks()->exists()) {
            throw OrderEditRefused::importedClient();
        }

        // P-278: the old values are read from the row loaded above, before the update.
        $before = ['name' => $client->name, 'phone' => $client->phone];
        $client->update(['name' => $name, 'phone' => $phone, 'phone_key' => PhoneKey::of($phone)]);
        ClientJournal::corrected($actor, $client, $order, $before, ['name' => $name, 'phone' => $phone]);

        return true;
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     * @return array{0: bool, 1: list<array{product: CatalogueProduct, from: CarbonImmutable, to: CarbonInterface, quantity: int, quote: RentalQuote}>}
     */
    private function writeLines(Order $order, array $lines, DepositRule $rule): array
    {
        /** @var Collection<int, OrderItem> $existing */
        $existing = OrderItem::query()->where('order_id', $order->id)->where('kind', OrderItemKind::Rental->value)
            ->with('rentalBooking')->get()->keyBy('id');

        $seen = [];
        $parsed = [];
        foreach ($lines as $line) {
            $itemId = isset($line['item_id']) && $line['item_id'] !== '' ? (int) $line['item_id'] : null;
            if ($itemId !== null && (! $existing->has($itemId) || isset($seen[$itemId]))) {
                throw OrderEditRefused::foreignLine();
            }
            if ($itemId !== null) {
                $seen[$itemId] = true;
            }
            $parsed[] = ['item' => $itemId === null ? null : $existing->get($itemId)] + OrderLineParser::parse($line);
        }

        $changed = false;
        $touched = [];
        $locationId = null;

        foreach ($existing as $id => $item) {
            if (! isset($seen[$id])) {
                $booking = $item->rentalBooking;
                $this->refuseIfInFleet($booking);
                $item->delete();
                $booking?->delete();
                $changed = true;
            }
        }

        foreach ($parsed as $line) {
            $item = $line['item'];
            $quote = $line['quote'];
            $unit = number_format($quote->unitPrice, 4, '.', '');
            $lineTotal = number_format($quote->totalPrice, 4, '.', '');

            if ($item !== null) {
                $booking = $item->rentalBooking;
                $same = $booking !== null
                    && (int) $item->catalogue_product_id === $line['product']->id
                    && (int) $item->quantity === $line['quantity']
                    && $booking->date_from->toDateString() === $line['from']->toDateString()
                    && $booking->date_to->toDateString() === $line['to']->toDateString();
                if ($same) {
                    continue;
                }
            }

            $bookingValues = [
                'catalogue_product_id' => $line['product']->id,
                'quantity' => $line['quantity'],
                'date_from' => $line['from']->toDateString(),
                'date_to' => $line['to']->toDateString(),
                'billed_days' => $quote->billedDays,
                'is_weekend' => $quote->weekend,
                'unit_price' => $unit,
                'total_price' => $lineTotal,
                'deposit_amount' => CreateOrder::lineDeposit($line, $rule),
            ];

            $this->refuseIfInFleet($item?->rentalBooking);

            if ($item === null || $item->rentalBooking === null) {
                $locationId ??= $this->soleCustomerLocationId();
                $booking = RentalBooking::create($bookingValues + [
                    'order_id' => $order->id,
                    'status' => CreateOrder::bookingStatus($order->status),
                    'channel' => $order->channel?->value,
                    'pickup_location_id' => $locationId,
                    'return_location_id' => $locationId,
                ]);
            } else {
                $booking = $item->rentalBooking;
                $booking->update($bookingValues);
            }

            $itemValues = [
                'catalogue_product_id' => $line['product']->id,
                'rental_booking_id' => $booking->id,
                'unit_price' => $unit,
                'quantity' => $line['quantity'],
                'total_price' => $lineTotal,
            ];
            if ($item === null) {
                OrderItem::create($itemValues + [
                    'order_id' => $order->id,
                    'catalogue_product_variant_id' => null,
                    'kind' => OrderItemKind::Rental,
                    'name_snapshot' => OrderLineParser::nameSnapshot($line['product'], $order->locale),
                ]);
            } else {
                if ((int) $item->catalogue_product_id !== $line['product']->id) {
                    $itemValues['name_snapshot'] = OrderLineParser::nameSnapshot($line['product'], $order->locale);
                }
                $item->update($itemValues);
            }

            if ($order->deposit_document_percent === null) {
                foreach (CustomDeposit::termsOf($rule) as $column => $value) {
                    $order->{$column} = $value;
                }
            }

            $changed = true;
            $touched[] = $line;
        }

        return [$changed, $touched];
    }

    /**
     * A booking that already has fleet history (an issue or receipt event, a unit's
     * occupancy) is the fleet's fact, and this operation does not touch the fleet:
     * deleting it would cascade the events away, re-dating it would leave the
     * occupancy on the old dates.
     */
    private function refuseIfInFleet(?RentalBooking $booking): void
    {
        if ($booking !== null && $booking->isInFleet()) {
            throw OrderEditRefused::bookingInFleet();
        }
    }

    /** One location exists (P-59); with several, the choice is not ours to make. */
    private function soleCustomerLocationId(): int
    {
        $ids = Location::query()
            ->where('role', LocationRole::Customer->value)->where('is_active', true)->pluck('id');

        if ($ids->count() !== 1) {
            throw new InvalidArgumentException("Expected exactly one active customer location, found {$ids->count()}.");
        }

        return (int) $ids->first();
    }
}
