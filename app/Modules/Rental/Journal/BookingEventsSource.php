<?php

namespace App\Modules\Rental\Journal;

use App\Access\Journal\JournalEntry;
use App\Access\Journal\JournalSource;
use App\Modules\Orders\Filament\Resources\Orders\OrderResource;
use App\Modules\Orders\Journal\OrderEventsSource;
use App\Modules\Orders\Models\Order;
use App\Modules\Rental\Enums\BookingStatus;
use App\Modules\Rental\Labels\BookingHistory;
use App\Modules\Rental\Labels\BookingStatusLabel;
use App\Modules\Rental\Models\RentalBooking;
use App\Modules\Rental\Models\RentalBookingEvent;

/**
 * P-280: the journal of bookings (P-235) for the screen of journals. A booking has no page of its own;
 * its home is the card of its order, so the line opens that. `rental_bookings.order_id` has no foreign
 * key (the orders table belongs to another module), so the order may be absent: then there is no link.
 * The journal has no `type`: its kind is the state the booking went TO.
 */
final class BookingEventsSource implements JournalSource
{
    public function key(): string
    {
        return 'bookings';
    }

    public function tab(): string
    {
        return __('Прокат');
    }

    public function model(): string
    {
        return RentalBookingEvent::class;
    }

    public function importedCondition(): ?string
    {
        return null;
    }

    public function kindColumn(): ?string
    {
        return 'to_status';
    }

    public function kinds(): array
    {
        $kinds = [];
        foreach (BookingStatus::cases() as $status) {
            $kinds[$status->value] = __('Бронь стала: :status', ['status' => mb_strtolower(BookingStatusLabel::label($status))]);
        }

        return $kinds;
    }

    public function searchColumns(): array
    {
        return ['note'];
    }

    public function entries(array $ids): array
    {
        $events = RentalBookingEvent::query()->with('actor')->whereKey($ids)->get();
        $bookings = RentalBooking::query()->whereKey($events->pluck('booking_id')->unique())->get(['id', 'order_id'])->keyBy('id');
        $orders = Order::query()->with('customer:id,name')->whereKey($bookings->pluck('order_id')->filter()->unique())->get(['id', 'number', 'customer_id'])->keyBy('id');

        $out = [];
        foreach ($events as $event) {
            $order = $orders[$bookings[$event->booking_id]->order_id ?? 0] ?? null;
            $text = BookingHistory::change($event);
            if ($event->note !== null && $event->note !== '') {
                $text .= ' — '.$event->note;
            }

            $out[$event->id] = new JournalEntry(
                $this->key(), $event->id, $event->occurred_at,
                $event->actor?->name ?? BookingHistory::NO_ACTOR, $event->actor !== null,
                __('Бронь :id', ['id' => $event->booking_id]).($order === null ? '' : ' · '.OrderEventsSource::subject($order)),
                $order === null ? null : OrderResource::getUrl('view', ['record' => $order->id]),
                $text, $this->kinds()[$event->to_status->value] ?? $event->to_status->value,
            );
        }

        return $out;
    }
}
