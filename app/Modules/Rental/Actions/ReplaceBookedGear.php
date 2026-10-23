<?php

namespace App\Modules\Rental\Actions;

use App\Models\User;
use App\Modules\Orders\Actions\CreateOrder;
use App\Modules\Orders\Actions\OrderEditRefused;
use App\Modules\Orders\Actions\OrderLineParser;
use App\Modules\Orders\Actions\OrderTotal;
use App\Modules\Orders\Exceptions\ImportedOrderIsReadOnly;
use App\Modules\Orders\Labels\ProductNameLabel;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderItem;
use App\Modules\Rental\Enums\BookingStatus;
use App\Modules\Rental\Enums\FleetUnitEventType;
use App\Modules\Rental\Enums\OccupancyCause;
use App\Modules\Rental\Enums\PriceChangeReason;
use App\Modules\Rental\Exceptions\ReplacementRefused;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\FleetUnit;
use App\Modules\Rental\Models\FleetUnitEvent;
use App\Modules\Rental\Models\Occupancy;
use App\Modules\Rental\Models\RentalBooking;
use App\Modules\Rental\Models\RentalBookingEvent;
use App\Modules\Rental\Models\RentalBookingPriceChange;
use App\Modules\Rental\Models\RentalShopSetting;
use App\Modules\Rental\Pricing\RentalQuote;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * P-187: the client accepted other gear ({@see AnswerReplacement}), and the booking becomes a booking
 * of that gear. The SAME row: its id, its order item, its history stay one.
 *
 * Not "cancel and book again" (P-176 showed why): that would write a cancellation and a new booking
 * that did not happen (ADR 0013, an event is a record of what took place). Here nothing is cancelled,
 * returned or issued; the booking keeps its status and nothing in `fleet_unit_events` says anything but
 * that the old pins came off.
 *
 * What moves, in the caller's transaction (this opens its own, which nests):
 *  - the booking's model, and money by the rules in force NOW, never carried over: {@see RentalQuote}
 *    for billed days, weekend flag, unit price and total (the new model's tariff), and the deposit by
 *    the rule of P-149 ({@see CreateOrder::lineDeposit()}, the base is the used variant), read with the
 *    settings of today. A dearer model makes the booking dearer, a cheaper one cheaper; nobody is
 *    asked to pay or given back by this: the difference is shown, the manager decides (a refund is
 *    {@see RefundBooking}, a surcharge is a talk).
 *  - the order item follows (model, name snapshot, prices) and `orders.total_amount` moves by the
 *    DIFFERENCE, as in {@see ExtendBooking}, so a discount in it stays.
 *  - the units pinned to the old model are let go, each with an `unpinned` event of the unit with the
 *    actor, the way {@see CancelBooking} does it. They are not of the new model and would hold units
 *    for a booking that is no longer on them.
 *  - a new end date, if the replacement comes with one, moves `date_to` only: nothing is pinned or
 *    issued any more, so there is no occupancy to move beside it.
 *  - a row of the journal of sums ({@see RentalBookingPriceChange}, P-196): was, now, ground `replacement`, actor,
 *    time. A refund of the difference after a cheaper replacement is measured from these rows.
 *  - a booking event with the actor (status unchanged) naming old and new model, old and new sum.
 *
 * P-205: the order total is written through {@see OrderTotal::set()}; a result below zero (a cheaper model on a
 * fully discounted order) is refused with {@see OrderEditRefused}, the whole replacement undone, and the screen catches it.
 *
 * Refused, and the caller's transaction with it: a unit of the booking already issued (the thing is out
 * and comes back by {@see ReceiveBooking}); the same model; a model not rented out or without a tariff;
 * an order imported from legacy (ADR 0029). Deposits already taken on the ORDER are not touched or
 * judged (P-188 allows them only after a first issue, and what to do with money taken against the old
 * figure is the owner's question); only the booking's expected `deposit_amount` follows the new model.
 */
final class ReplaceBookedGear
{
    public function __invoke(RentalBooking $booking, CatalogueProduct $replacement, User $actor, string $offered, ?CarbonInterface $newDateTo = null): ReplacedGear
    {
        if (! $booking->exists || ! $replacement->exists || ! $actor->exists) {
            throw new InvalidArgumentException('Replacing needs a stored booking, model and actor.');
        }

        return DB::transaction(function () use ($booking, $replacement, $actor, $offered, $newDateTo): ReplacedGear {
            $current = RentalBooking::query()->lockForUpdate()->findOrFail($booking->getKey());
            if (! in_array($current->status, [BookingStatus::Request, BookingStatus::Verbal, BookingStatus::Paid], true)) {
                throw new InvalidArgumentException("A booking in status {$current->status->value} is not replaced.");
            }
            if ($current->catalogue_product_id === null) {
                throw ReplacementRefused::noModel();
            }
            if ($current->catalogue_product_id === $replacement->getKey()) {
                throw ReplacementRefused::sameProduct();
            }

            $rows = Occupancy::query()->where('booking_id', $current->getKey())
                ->where('cause', OccupancyCause::Booking->value)->whereNull('actual_to')
                ->orderBy('id')->lockForUpdate()->get();
            if ($rows->contains(fn (Occupancy $o) => $o->actual_from !== null)) {
                throw ReplacementRefused::unitOut();
            }

            $order = $current->order_id === null ? null : Order::query()->lockForUpdate()->find($current->order_id);
            if ($order !== null && $order->legacy_id !== null) {
                throw ImportedOrderIsReadOnly::forEdit();
            }

            $new = CatalogueProduct::query()->with('tariff')->findOrFail($replacement->getKey());
            $name = ProductNameLabel::of($new);
            $old = CatalogueProduct::query()->findOrFail($current->catalogue_product_id);
            $oldName = ProductNameLabel::of($old);
            if (! $new->is_rentable) {
                throw ReplacementRefused::notRentable($name);
            }

            $from = CarbonImmutable::parse($current->date_from)->startOfDay();
            $wasTo = $current->date_to->toDateString();
            $to = $newDateTo === null ? CarbonImmutable::parse($wasTo)->startOfDay() : CarbonImmutable::parse($newDateTo)->startOfDay();
            if ($to->lt($from)) {
                throw ReplacementRefused::dateBeforeStart($from->toDateString(), $to->toDateString());
            }

            $quote = RentalQuote::for($new, $from, $to, (float) $current->quantity);
            if (! $quote->isPriced()) {
                throw ReplacementRefused::notPriced($name);
            }

            $wasTotal = number_format((float) $current->total_price, 4, '.', '');
            $unitPrice = number_format($quote->unitPrice, 4, '.', '');
            $nowTotal = number_format($quote->totalPrice, 4, '.', '');
            $wasDeposit = $current->deposit_amount;
            $deposit = CreateOrder::lineDeposit(
                ['product' => $new, 'quantity' => (int) $current->quantity],
                RentalShopSetting::current()->depositRule(),
            );

            $now = now();
            foreach ($rows->whereNotNull('fleet_unit_id') as $row) {
                $unit = FleetUnit::query()->lockForUpdate()->findOrFail($row->fleet_unit_id);
                FleetUnitEvent::create([
                    'fleet_unit_id' => $unit->getKey(),
                    'actor_id' => $actor->getKey(),
                    'location_id' => $unit->current_location_id,
                    'type' => FleetUnitEventType::Unpinned,
                    'occurred_at' => $now,
                    'from_status' => $unit->status,
                    'to_status' => $unit->status,
                    'note' => "Booking #{$current->getKey()} moved to another model (force majeure replacement)",
                ]);
            }
            Occupancy::query()->whereKey($rows->pluck('id')->all())->delete();

            $current->update([
                'catalogue_product_id' => $new->getKey(),
                'date_to' => $to->toDateString(),
                'billed_days' => $quote->billedDays,
                'is_weekend' => $quote->weekend,
                'unit_price' => $unitPrice,
                'total_price' => $nowTotal,
                'deposit_amount' => $deposit,
            ]);

            RentalBookingPriceChange::create([
                'booking_id' => $current->getKey(),
                'was_total' => $wasTotal,
                'now_total' => $nowTotal,
                'reason' => PriceChangeReason::Replacement,
                'actor_id' => $actor->getKey(),
                'changed_at' => $now,
            ]);

            $items = OrderItem::query()->where('rental_booking_id', $current->getKey())->lockForUpdate()->get();
            foreach ($items as $item) {
                $item->update([
                    'catalogue_product_id' => $new->getKey(),
                    'name_snapshot' => OrderLineParser::nameSnapshot($new, $order?->locale),
                    'unit_price' => $unitPrice,
                    'total_price' => $nowTotal,
                ]);
            }
            if ($order !== null && $items->isNotEmpty()) {
                OrderTotal::set($order, bcadd((string) $order->total_amount, bcsub($nowTotal, $wasTotal, 4), 4), 'Заміна товару в броні');
            }

            $note = mb_substr("Форсмажор, заміна: «{$oldName}» -> «{$name}», сума {$this->grn($wasTotal)} -> {$this->grn($nowTotal)} грн. Запропоновано: {$offered}", 0, 255);
            $event = RentalBookingEvent::create([
                'booking_id' => $current->getKey(),
                'actor_id' => $actor->getKey(),
                'location_id' => $current->pickup_location_id,
                'from_status' => $current->status,
                'to_status' => $current->status,
                'occurred_at' => $now,
                'note' => $note,
            ]);

            $booking->setRawAttributes($current->fresh()->getAttributes(), true);

            return new ReplacedGear($booking, $event, $oldName, $name, $wasTotal, $nowTotal, $wasDeposit === null ? null : (string) $wasDeposit, $deposit, $rows->whereNotNull('fleet_unit_id')->count());
        });
    }

    private function grn(string $amount): string
    {
        return number_format((float) $amount, 0, '.', ' ');
    }
}
