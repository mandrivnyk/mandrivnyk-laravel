<?php

namespace App\Modules\Orders\Actions;

use App\Models\User;
use App\Modules\Customers\Enums\ClientSource;
use App\Modules\Customers\Etl\PhoneKey;
use App\Modules\Customers\Models\Client;
use App\Modules\Orders\Enums\OrderChannel;
use App\Modules\Orders\Enums\OrderEventType;
use App\Modules\Orders\Enums\OrderItemKind;
use App\Modules\Orders\Enums\OrderItemVariantRole;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderEvent;
use App\Modules\Orders\Models\OrderItem;
use App\Modules\Orders\Numbering\OrderNumber;
use App\Modules\Orders\Sale\NewForSale;
use App\Modules\Orders\Sale\UsedForSale;
use App\Modules\Rental\Availability\BookingConflicts;
use App\Modules\Rental\Deposit\DepositRule;
use App\Modules\Rental\Deposit\ProductDeposit;
use App\Modules\Rental\Enums\BookingStatus;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Enums\VariantCondition;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\RentalBooking;
use App\Modules\Rental\Models\RentalShopSetting;
use App\Modules\Rental\Pricing\RentalQuote;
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
 * those line totals less the discount ({@see OrderTotal}, P-199); a new order has
 * none, and shipping never enters the total (the recipient pays the carrier).
 *
 * Nothing is refused for availability (ADR 0010): any product, any dates, any
 * quantity. Conflicts are looked up after the write and returned for the
 * screen to show. P-149: each line's booking carries the deposit the rule gives
 * it (`ProductDeposit`, `null` when nothing is priced), and the order copies the
 * rule's terms, so a later change of the settings does not move it. Left empty
 * on purpose: what the client really left (`deposits`, ADR 0015), the fleet
 * unit (assigned at issue, ADR 0011), delivery, discount.
 *
 * P-221: the channel is what the caller names (`$channel`); not named, it is NULL ("unknown"),
 * never a guess from other signs. The booking of each line carries the same.
 *
 * P-342: the storefront's request comes through here too, and is not a second way to make an order.
 * `$actor` may be NULL - the visitor is no user and no service user stands in for them - but ONLY
 * with the `site` channel; any other channel without an actor is refused, so the manager's way stays
 * as strict as it was. A NULL actor is written as such on the `create` event. `$delivery` and
 * `$comment` are what the visitor typed (text, as the manager's form takes it); not given, they are
 * left empty as before.
 *
 * P-447: a request from the storefront may also carry used pieces to buy (`$saleVariantIds`, variant ids). Each becomes a
 * `sale` item - quantity 1 at the variant's own price - with NO booking, no dates and no deposit; its price is in the
 * order total. The variant's row is locked first and the piece is refused when another unfinished order holds it
 * ({@see UsedForSale}). The park is not touched: the order does not take a unit out of it, and says so in a `comment`
 * event with no actor, which the journal shows as the site's - the manager writes the unit off himself, once he has
 * confirmed. A request may be sale alone: an order needs at least one line of either kind.
 *
 * P-483: the same ids may name NEW variants; those go to {@see NewForSale::lockAndTake()} (a quantity left, not a piece
 * held), become the same kind of `sale` item at the variant's own price, and the order says in a `comment` event that
 * the stock is the legacy one as of {@see NewForSale::STOCK_AS_OF} and the manager confirms the availability.
 *
 * P-217: the order gets a provisional number ({@see OrderNumber::PROVISIONAL_FROM}).
 *
 * The status is set at creation only; later it moves through
 * {@see TransitionOrder} (P-83). The order has no `legacy_id`, so it is "ours"
 * (ADR 0029, P-85).
 *
 * Each line: `['product_id' => int, 'date_from' => string, 'date_to' => string, 'quantity' => int]`.
 * The client: exactly one of `$clientId` and `$newClient` (`['name', 'phone']`, `email` optional).
 */
final class CreateOrder
{
    public function __construct(private readonly BookingConflicts $conflicts = new BookingConflicts) {}

    /**
     * @param  list<array{product_id: int|string, date_from: string, date_to: string, quantity: int|string}>  $lines
     * @param  array{name?: ?string, phone?: ?string, email?: ?string}|null  $newClient
     */
    public function __invoke(
        ?User $actor,
        ?int $clientId,
        ?array $newClient,
        array $lines,
        OrderStatus $status = OrderStatus::Processing,
        ?CustomDeposit $customDeposit = null,
        ?OrderChannel $channel = null,
        ?DeliveryCorrection $delivery = null,
        ?string $comment = null,
        ?string $locale = null,
        array $saleVariantIds = [],
        array $saleQuantities = [],
    ): CreatedOrder {
        if ($actor !== null && ! $actor->exists) {
            throw new InvalidArgumentException('Creating an order needs a stored actor.');
        }
        if ($actor === null && ! ($channel?->mayHaveNoActor() ?? false)) {
            throw new InvalidArgumentException('Creating an order without an actor is for the site channel alone (P-342).');
        }
        if (($clientId === null) === ($newClient === null)) {
            throw new InvalidArgumentException('Name exactly one client: an existing one or a new one.');
        }
        if ($lines === [] && $saleVariantIds === []) {
            throw new InvalidArgumentException('An order needs at least one line.');
        }

        $parsed = array_map(fn (array $line): array => OrderLineParser::parse($line), array_values($lines));

        $rule = RentalShopSetting::current()->depositRule();

        return DB::transaction(function () use ($actor, $clientId, $newClient, $parsed, $status, $rule, $customDeposit, $channel, $delivery, $comment, $locale, $saleVariantIds, $saleQuantities): CreatedOrder {
            // P-449: the number's lock before the client or anything else is read.
            OrderNumber::holdTheCounter();
            $client = $clientId !== null ? Client::query()->findOrFail($clientId) : $this->newClient($newClient);
            $locationId = $this->soleCustomerLocationId();

            $order = Order::create([
                'site' => 'prokat',
                'number' => OrderNumber::nextProvisional(),
                'customer_id' => $client->id,
                'status' => $status,
                'channel' => $channel,
                'locale' => $locale,
                'currency' => 'UAH',
                'total_amount' => '0',
                'discount_amount' => '0',
                'shipping_amount' => '0',
                'comment' => $comment === null || trim($comment) === '' ? null : trim($comment),
            ] + CustomDeposit::termsOf($rule) + CustomDeposit::columns($customDeposit) + ($delivery?->columns() ?? []));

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
                    'deposit_amount' => self::lineDeposit($line, $rule),
                    'status' => self::bookingStatus($status),
                    'channel' => $channel?->value,
                    'pickup_location_id' => $locationId,
                    'return_location_id' => $locationId,
                ]);

                OrderItem::create([
                    'order_id' => $order->id,
                    'catalogue_product_id' => $line['product']->id,
                    // P-494: the variant the visitor chose on the page, when the product had a choice to make.
                    // A line without one (a manager's line, an old cart) keeps the null it always had.
                    'catalogue_product_variant_id' => ($line['variant'] ?? null)?->id,
                    // P-542: what that link means - a wish for a new variant, or the very piece (a used row).
                    'variant_role' => isset($line['variant']) ? OrderItemVariantRole::for(OrderItemKind::Rental, $line['variant']->condition) : null,
                    'rental_booking_id' => $booking->id,
                    'kind' => OrderItemKind::Rental,
                    'name_snapshot' => OrderLineParser::nameSnapshot($line['product'], $locale),
                    'unit_price' => $unit,
                    'quantity' => $line['quantity'],
                    'total_price' => $lineTotal,
                ]);

                $total = bcadd($total, $lineTotal, 4);
                $found->push($this->conflicts->find($line['product']->id, $line['from'], $line['to'], $order->id));
            }

            $saleNotes = [];
            if ($saleVariantIds !== []) {
                // P-483: a used piece and a new variant are two rules (one piece held or free / a quantity left). Which is which is read
                // from the rows UNDER THEIR LOCK, in id order - a plain read here would pin the transaction's snapshot before the
                // locking reads below (P-449). An id with no row goes to the used rule, which refuses it by name.
                $ids = array_values(array_unique(array_map('intval', $saleVariantIds)));
                sort($ids);
                $newIds = CatalogueProductVariant::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()
                    ->filter(fn (CatalogueProductVariant $v): bool => $v->condition === VariantCondition::New)
                    ->pluck('id')->map(fn ($id) => (int) $id)->all();
                $usedIds = array_values(array_diff($ids, $newIds));

                $variants = $usedIds === [] ? collect() : UsedForSale::lockAndAssertFree($usedIds);
                foreach ($variants as $variant) {
                    $price = number_format((float) $variant->price, 4, '.', '');
                    $name = OrderLineParser::itemNameSnapshot($variant->product, $locale).' (Б/У)';
                    OrderItem::create([
                        'order_id' => $order->id,
                        'catalogue_product_id' => $variant->catalogue_product_id,
                        'catalogue_product_variant_id' => $variant->id,
                        'variant_role' => OrderItemVariantRole::for(OrderItemKind::Sale, $variant->condition),
                        'rental_booking_id' => null,
                        'kind' => OrderItemKind::Sale,
                        'name_snapshot' => $name,
                        'unit_price' => $price,
                        'quantity' => 1,
                        'total_price' => $price,
                    ]);
                    $total = bcadd($total, $price, 4);
                    $saleNotes[] = "Купівля б/у: «{$name}», ".OrderTotal::show($price).' грн. Одиницю з парку це замовлення не знімає: після підтвердження її списує менеджер.';
                }

                // P-614: a new thing is stock, so the order may ask for several. The number is checked UNDER THE
                // LOCK, with everything else, and a used piece is still one - there is one of it.
                $fresh = $newIds === [] ? collect() : NewForSale::lockAndTake($newIds, $saleQuantities);
                foreach ($fresh as $variant) {
                    $price = number_format((float) $variant->price, 4, '.', '');
                    $units = max(1, (int) ($saleQuantities[(int) $variant->id] ?? 1));
                    $sum = number_format((float) $variant->price * $units, 4, '.', '');
                    $name = NewForSale::lineName($variant, $locale ?? 'uk');
                    OrderItem::create([
                        'order_id' => $order->id,
                        'catalogue_product_id' => $variant->catalogue_product_id,
                        'catalogue_product_variant_id' => $variant->id,
                        'variant_role' => OrderItemVariantRole::for(OrderItemKind::Sale, $variant->condition),
                        'rental_booking_id' => null,
                        'kind' => OrderItemKind::Sale,
                        'name_snapshot' => $name,
                        'unit_price' => $price,
                        'quantity' => $units,
                        'total_price' => $sum,
                    ]);
                    $total = bcadd($total, $sum, 4);
                    $saleNotes[] = "Купівля нового: «{$name}», {$units} шт по ".OrderTotal::show($price).' грн за одиницю. '
                        .'Залишок нового взято з легасі станом на '.NewForSale::STOCK_AS_OF.' і після того не оновлювався, тож наявність підтверджує менеджер, а не сайт. '
                        .'Парку це замовлення не стосується.';
                }
            }

            OrderDiscountLimit::assertWithin($total, (string) $order->discount_amount);
            OrderTotal::set($order, OrderTotal::payable($total, (string) $order->discount_amount), 'Створення замовлення');

            OrderEvent::create([
                'order_id' => $order->id,
                'type' => OrderEventType::Create,
                'actor_id' => $actor?->id,
                'from_status' => null,
                'to_status' => $status,
                'occurred_at' => now(),
            ]);

            foreach ($saleNotes as $note) {
                OrderEvent::create([
                    'order_id' => $order->id,
                    'type' => OrderEventType::Comment,
                    'actor_id' => null,
                    'note' => $note,
                    'occurred_at' => now(),
                ]);
            }

            return new CreatedOrder($order, $found->values()->all());
        });
    }

    /** P-149: the deposit of a line by the rule: unit deposit times quantity, `null` when no price is known. */
    public static function lineDeposit(array $line, DepositRule $rule): ?string
    {
        $line['product']->loadMissing('variants');
        $amount = ProductDeposit::for($line['product'], $rule)->forQuantity($line['quantity']);

        return $amount === null ? null : number_format($amount, 2, '.', '');
    }

    private function newClient(array $data): Client
    {
        $name = trim((string) ($data['name'] ?? ''));
        $phone = trim((string) ($data['phone'] ?? ''));
        $email = trim((string) ($data['email'] ?? ''));

        if ($name === '' || $phone === '') {
            throw new InvalidArgumentException('A new client needs at least a name and a phone (order-schema.md).');
        }

        return Client::create([
            'name' => $name,
            'phone' => $phone,
            'phone_key' => PhoneKey::of($phone),
            'email' => $email === '' ? null : $email,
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
