<?php

namespace App\Modules\Rental\Actions;

use App\Models\User;
use App\Modules\Orders\Actions\OrderEditRefused;
use App\Modules\Orders\Actions\OrderTotal;
use App\Modules\Orders\Enums\OrderEventType;
use App\Modules\Orders\Exceptions\ImportedOrderIsReadOnly;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderEvent;
use App\Modules\Orders\Models\OrderItem;
use App\Modules\Rental\Availability\BookingConflicts;
use App\Modules\Rental\Enums\BookingStatus;
use App\Modules\Rental\Enums\OccupancyCause;
use App\Modules\Rental\Enums\PriceChangeReason;
use App\Modules\Rental\Exceptions\BookingNotExtendable;
use App\Modules\Rental\Fleet\UnitAvailability;
use App\Modules\Rental\Models\Occupancy;
use App\Modules\Rental\Models\RentalBooking;
use App\Modules\Rental\Models\RentalBookingEvent;
use App\Modules\Rental\Models\RentalBookingPriceChange;
use App\Modules\Rental\Pricing\RentalQuote;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * P-176: the client rings that he will hand the thing back later, and the booking is extended.
 *
 * Not "receive and issue again": that would write a return and an issue that did not happen
 * (ADR 0013, an event is a record of what took place) and would free the unit for a moment.
 * Here the unit never leaves its occupancy: `bookings.date_to` and `planned_to` of every open
 * occupancy row of the booking (issued or merely set aside, one booking of N may have both)
 * move to the new date in one transaction. `IssueUnit` takes `planned_to` from `date_to`, so a
 * unit of the same booking issued later gets the new date too.
 *
 * Allowed for an `issued` booking only, and only forward: coming back earlier is
 * {@see ReceiveBooking}. Overdue is fine, that is the very reason this exists; the date may even
 * still be in the past (the client was late and the manager records how late): an open issued
 * occupancy whose planned end has passed is held until today anyway ({@see UnitAvailability}).
 *
 * Money by the rule that priced the booking, {@see RentalQuote}: `billed_days`, `is_weekend`,
 * `unit_price`, `total_price`; the order item follows and `orders.total_amount` moves by the
 * difference (so a discount or anything else in it stays). The deposit is not touched: its base
 * is the price of the used variant, not the days (P-149). An order that came from legacy is
 * read-only (ADR 0029) and is refused.
 *
 * Overlap with another booking is not refused (ADR 0010): the other booking is found and
 * returned, and nothing is done to it. The extended booking is `issued`, the strongest rung: the
 * thing is physically with the client.
 *
 * P-205: the order total is written through {@see OrderTotal::set()}, which refuses a result below zero (a fully
 * discounted order and a re-priced, cheaper extension) with {@see OrderEditRefused}; the screen catches it.
 *
 * P-196: the change of the sum is also a row of the journal ({@see RentalBookingPriceChange}, ground `extension`).
 * It is NOT a ground for a refund: the sum only grows here, and a refund after a replacement is measured
 * from `replacement` rows alone ({@see RefundBooking}).
 *
 * Writes: a booking event (actor, status unchanged `issued` -> `issued`, the note names the new date,
 * the old one and the reason) and an `edit` event of the order. No unit event: nothing happened to the unit.
 */
final class ExtendBooking
{
    public const MARKER = 'Продовжено до ';

    /** The note column is 255; the marker, two dates and the punctuation leave this much. */
    public const MAX_REASON = 150;

    public function __construct(private readonly BookingConflicts $conflicts = new BookingConflicts) {}

    public function __invoke(RentalBooking $booking, CarbonInterface|string $newDateTo, User $actor, string $reason): ExtendedBooking
    {
        if (! $booking->exists || ! $actor->exists) {
            throw new InvalidArgumentException('Extending needs a stored booking and actor.');
        }
        $reason = trim($reason);
        if ($reason === '') {
            throw BookingNotExtendable::reasonMissing();
        }
        if (mb_strlen($reason) > self::MAX_REASON) {
            throw BookingNotExtendable::reasonTooLong(self::MAX_REASON);
        }
        $to = CarbonImmutable::parse($newDateTo)->startOfDay();

        return DB::transaction(function () use ($booking, $to, $actor, $reason): ExtendedBooking {
            $current = RentalBooking::query()->lockForUpdate()->findOrFail($booking->getKey());

            if ($current->status !== BookingStatus::Issued) {
                throw BookingNotExtendable::notOut($current->status->value);
            }
            $wasTo = $current->date_to->toDateString();
            if ($to->toDateString() <= $wasTo) {
                throw BookingNotExtendable::notLater($wasTo, $to->toDateString());
            }
            if ($current->catalogue_product_id === null) {
                throw BookingNotExtendable::noModel();
            }

            $order = $current->order_id === null ? null : Order::query()->lockForUpdate()->find($current->order_id);
            if ($order !== null && $order->legacy_id !== null) {
                throw ImportedOrderIsReadOnly::forEdit();
            }

            $quote = RentalQuote::for($current->product()->with('tariff')->firstOrFail(), CarbonImmutable::parse($current->date_from)->startOfDay(), $to, (float) $current->quantity);
            if (! $quote->isPriced()) {
                throw BookingNotExtendable::notPriced();
            }

            $wasTotal = number_format((float) $current->total_price, 4, '.', '');
            $unitPrice = number_format($quote->unitPrice, 4, '.', '');
            $nowTotal = number_format($quote->totalPrice, 4, '.', '');

            $current->update([
                'date_to' => $to->toDateString(),
                'billed_days' => $quote->billedDays,
                'is_weekend' => $quote->weekend,
                'unit_price' => $unitPrice,
                'total_price' => $nowTotal,
            ]);

            $now = now();
            RentalBookingPriceChange::create([
                'booking_id' => $current->getKey(),
                'was_total' => $wasTotal,
                'now_total' => $nowTotal,
                'reason' => PriceChangeReason::Extension,
                'actor_id' => $actor->getKey(),
                'changed_at' => $now,
            ]);

            $rows = Occupancy::query()->where('booking_id', $current->getKey())
                ->where('cause', OccupancyCause::Booking->value)->whereNull('actual_to')
                ->orderBy('id')->lockForUpdate()->get();
            foreach ($rows as $row) {
                $row->update(['planned_to' => $to->toDateString()]);
            }

            $event = RentalBookingEvent::create([
                'booking_id' => $current->getKey(),
                'actor_id' => $actor->getKey(),
                'location_id' => $current->pickup_location_id,
                'from_status' => BookingStatus::Issued,
                'to_status' => BookingStatus::Issued,
                'occurred_at' => $now,
                'note' => self::MARKER.$to->format('d.m.Y').' (було '.CarbonImmutable::parse($wasTo)->format('d.m.Y').'): '.$reason,
            ]);

            if ($order !== null) {
                $this->followOrder($order, $current, $unitPrice, $nowTotal, $wasTotal, $actor, $now, $event->note);
            }

            $added = CarbonImmutable::parse($wasTo)->addDay();
            $conflicts = $this->conflicts->find($current->catalogue_product_id, $added, $to)
                ->reject(fn (RentalBooking $other) => $other->getKey() === $current->getKey())->values();
            $units = $rows->pluck('fleet_unit_id')->filter()->all();
            $unitConflicts = $units === [] ? collect() : Occupancy::query()
                ->whereIn('fleet_unit_id', $units)
                ->where('cause', OccupancyCause::Booking->value)
                ->where('booking_id', '!=', $current->getKey())
                ->whereNull('actual_to')
                ->whereDate('planned_from', '<=', $to->toDateString())
                ->whereDate('planned_to', '>=', $added->toDateString())
                ->orderBy('planned_from')->orderBy('id')->get();

            $booking->setRawAttributes($current->fresh()->getAttributes(), true);

            return new ExtendedBooking($booking, $event, $wasTo, $wasTotal, $nowTotal, $conflicts, $unitConflicts);
        });
    }

    private function followOrder(Order $order, RentalBooking $booking, string $unitPrice, string $nowTotal, string $wasTotal, User $actor, CarbonInterface $now, string $note): void
    {
        $items = OrderItem::query()->where('rental_booking_id', $booking->getKey())->lockForUpdate()->get();
        foreach ($items as $item) {
            $item->update(['unit_price' => $unitPrice, 'total_price' => $nowTotal]);
        }

        if ($items->isNotEmpty()) {
            OrderTotal::set($order, bcadd((string) $order->total_amount, bcsub($nowTotal, $wasTotal, 4), 4), 'Продовження прокату');
        }

        OrderEvent::create([
            'order_id' => $order->getKey(),
            'type' => OrderEventType::Edit,
            'actor_id' => $actor->getKey(),
            'from_status' => null,
            'to_status' => null,
            'occurred_at' => $now,
            'note' => $note,
        ]);
    }
}
