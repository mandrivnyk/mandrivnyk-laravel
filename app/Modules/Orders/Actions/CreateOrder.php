<?php

namespace App\Modules\Orders\Actions;

use App\Models\User;
use App\Modules\Customers\Enums\ClientSource;
use App\Modules\Customers\Etl\PhoneKey;
use App\Modules\Customers\Models\Client;
use App\Modules\Orders\Enums\OrderChannel;
use App\Modules\Orders\Enums\OrderEventType;
use App\Modules\Orders\Enums\OrderItemKind;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Filament\OrderFormPresenter;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderEvent;
use App\Modules\Orders\Models\OrderItem;
use App\Modules\Rental\Availability\BookingConflicts;
use App\Modules\Rental\Enums\BookingStatus;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\RentalBooking;
use App\Modules\Rental\Pricing\RentalQuote;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * P-86: a manager takes an order by phone. One operation, one transaction:
 * the client (existing or new), the order, and for every rental line its
 * booking and its item, and the `create` event with the actor.
 *
 * Money is never computed here: each line is priced by {@see RentalQuote},
 * which hands the numbers to `PriceCalculator`. The order total is the sum of
 * those line totals (no discount, no shipping: no rule for either exists).
 *
 * Nothing is refused for availability (ADR 0010): any product, any dates, any
 * quantity. Conflicts are looked up after the write and returned for the
 * screen to show. Left empty on purpose: the deposit (taken at issue, ADR
 * 0015), the fleet unit (assigned at issue, ADR 0011), delivery, discount.
 *
 * The status is set at creation only; later it moves through
 * {@see TransitionOrder} (P-83). The order has no `legacy_id`, so it is "ours"
 * (ADR 0029, P-85).
 *
 * Each line: `['product_id' => int, 'date_from' => string, 'date_to' => string, 'quantity' => int]`.
 * The client: exactly one of `$clientId` and `$newClient` (`['name', 'phone']`).
 */
final class CreateOrder
{
    public function __construct(private readonly BookingConflicts $conflicts = new BookingConflicts) {}

    /**
     * @param  list<array{product_id: int|string, date_from: string, date_to: string, quantity: int|string}>  $lines
     * @param  array{name?: ?string, phone?: ?string}|null  $newClient
     */
    public function __invoke(
        User $actor,
        ?int $clientId,
        ?array $newClient,
        array $lines,
        OrderStatus $status = OrderStatus::Processing,
    ): CreatedOrder {
        if (! $actor->exists) {
            throw new InvalidArgumentException('Creating an order needs a stored actor.');
        }
        if (($clientId === null) === ($newClient === null)) {
            throw new InvalidArgumentException('Name exactly one client: an existing one or a new one.');
        }
        if ($lines === []) {
            throw new InvalidArgumentException('An order needs at least one line.');
        }

        $parsed = array_map(fn (array $line): array => $this->parseLine($line), array_values($lines));

        return DB::transaction(function () use ($actor, $clientId, $newClient, $parsed, $status): CreatedOrder {
            $client = $clientId !== null ? Client::query()->findOrFail($clientId) : $this->newClient($newClient);
            $locationId = $this->soleCustomerLocationId();

            $order = Order::create([
                'site' => 'prokat',
                'customer_id' => $client->id,
                'status' => $status,
                'channel' => OrderChannel::Phone,
                'currency' => 'UAH',
                'total_amount' => '0',
                'discount_amount' => '0',
                'shipping_amount' => '0',
            ]);

            $total = '0';
            /** @var Collection<int, Collection> $found */
            $found = collect();

            foreach ($parsed as $line) {
                $quote = $line['quote'];
                $unit = number_format($quote->unitPrice, 4, '.', '');
                $lineTotal = number_format($quote->totalPrice, 4, '.', '');

                $booking = RentalBooking::create([
                    'order_id' => $order->id,
                    'catalogue_product_id' => $line['product']->id,
                    'quantity' => $line['quantity'],
                    'date_from' => $line['from']->toDateString(),
                    'date_to' => $line['to']->toDateString(),
                    'billed_days' => $quote->billedDays,
                    'is_weekend' => $quote->weekend,
                    'unit_price' => $unit,
                    'total_price' => $lineTotal,
                    'deposit_amount' => null,
                    'status' => self::bookingStatus($status),
                    'channel' => OrderChannel::Phone->value,
                    'pickup_location_id' => $locationId,
                    'return_location_id' => $locationId,
                ]);

                OrderItem::create([
                    'order_id' => $order->id,
                    'catalogue_product_id' => $line['product']->id,
                    'catalogue_product_variant_id' => null,
                    'rental_booking_id' => $booking->id,
                    'kind' => OrderItemKind::Rental,
                    'name_snapshot' => $this->nameSnapshot($line['product']),
                    'unit_price' => $unit,
                    'quantity' => $line['quantity'],
                    'total_price' => $lineTotal,
                ]);

                $total = bcadd($total, $lineTotal, 4);
                $found->push($this->conflicts->find($line['product']->id, $line['from'], $line['to'], $order->id));
            }

            $order->forceFill(['total_amount' => $total])->save();

            OrderEvent::create([
                'order_id' => $order->id,
                'type' => OrderEventType::Create,
                'actor_id' => $actor->id,
                'from_status' => null,
                'to_status' => $status,
                'occurred_at' => now(),
            ]);

            return new CreatedOrder($order, $found->values()->all());
        });
    }

    /** @return array{product: CatalogueProduct, from: CarbonImmutable, to: CarbonImmutable, quantity: int, quote: RentalQuote} */
    private function parseLine(array $line): array
    {
        $product = CatalogueProduct::query()->with('tariff')->findOrFail((int) $line['product_id']);
        $from = CarbonImmutable::parse($line['date_from'])->startOfDay();
        $to = CarbonImmutable::parse($line['date_to'])->startOfDay();
        $quantity = (int) $line['quantity'];

        if ($to->lt($from)) {
            throw new InvalidArgumentException('The return date is before the pickup date.');
        }
        if ($quantity < 1) {
            throw new InvalidArgumentException('Quantity is at least 1.');
        }

        // P-87: refused before anything is written; no zero-priced line is ever stored.
        if (! $product->is_rentable) {
            throw OrderLineRefused::notRentable(OrderFormPresenter::productName($product));
        }
        $quote = RentalQuote::for($product, $from, $to, (float) $quantity);
        if (! $quote->isPriced()) {
            throw OrderLineRefused::noTariff(OrderFormPresenter::productName($product));
        }

        return ['product' => $product, 'from' => $from, 'to' => $to, 'quantity' => $quantity, 'quote' => $quote];
    }

    private function newClient(array $data): Client
    {
        $name = trim((string) ($data['name'] ?? ''));
        $phone = trim((string) ($data['phone'] ?? ''));

        if ($name === '' || $phone === '') {
            throw new InvalidArgumentException('A new client needs at least a name and a phone (order-schema.md).');
        }

        return Client::create([
            'name' => $name,
            'phone' => $phone,
            'phone_key' => PhoneKey::of($phone),
            'source_site' => ClientSource::Prokat,
        ]);
    }

    /** One location exists (P-59); with several, the choice is not ours to make. */
    private function soleCustomerLocationId(): int
    {
        $ids = Location::query()->where('role', LocationRole::Customer->value)->where('is_active', true)->pluck('id');

        if ($ids->count() !== 1) {
            throw new InvalidArgumentException("Expected exactly one active customer location, found {$ids->count()}.");
        }

        return (int) $ids->first();
    }

    /**
     * Same order as the card's "current name" (ru, then uk), so a fresh order
     * never shows a name that "differs" from its own snapshot.
     */
    private function nameSnapshot(CatalogueProduct $product): string
    {
        $product->loadMissing('translations');

        return $product->translations->firstWhere('locale', 'ru')?->name
            ?? $product->translations->firstWhere('locale', 'uk')?->name
            ?? $product->slug;
    }

    /**
     * An order status and a booking status are two ladders (ADR 0010); the
     * order ones without a booking twin go to the one of equal strength:
     * `processing` (0) is a request, `shipped` (3) is issued.
     */
    public static function bookingStatus(OrderStatus $status): BookingStatus
    {
        return match ($status) {
            OrderStatus::Request, OrderStatus::Processing => BookingStatus::Request,
            OrderStatus::Verbal => BookingStatus::Verbal,
            OrderStatus::Paid => BookingStatus::Paid,
            OrderStatus::Issued, OrderStatus::Shipped => BookingStatus::Issued,
            OrderStatus::Returned => BookingStatus::Returned,
        };
    }
}
