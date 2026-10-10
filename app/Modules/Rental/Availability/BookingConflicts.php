<?php

namespace App\Modules\Rental\Availability;

use App\Modules\Rental\Enums\BookingStatus;
use App\Modules\Rental\Models\RentalBooking;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * ADR 0010: the system shows a conflict, the manager decides. This only
 * looks; nothing here refuses anything.
 *
 * A conflict is another live booking of the same product whose period touches
 * the asked one (both ends inclusive: a return day and a pickup day on the
 * same date are shown, the manager knows whether the equipment turns round).
 * `returned` and `cancelled` free the equipment and are not conflicts. The
 * fleet is empty today (ADR 0011), so there is no capacity to compare with:
 * what is shown is the overlapping bookings and their quantities.
 */
final class BookingConflicts
{
    /** @return Collection<int, RentalBooking> */
    public function find(int $productId, CarbonInterface $from, CarbonInterface $to, ?int $exceptOrderId = null): Collection
    {
        return RentalBooking::query()
            ->where('catalogue_product_id', $productId)
            ->whereNotIn('status', [BookingStatus::Returned->value, BookingStatus::Cancelled->value])
            ->whereDate('date_from', '<=', $to->toDateString())
            ->whereDate('date_to', '>=', $from->toDateString())
            ->when($exceptOrderId !== null, fn ($q) => $q->where('order_id', '!=', $exceptOrderId))
            ->orderBy('date_from')
            ->orderBy('id')
            ->get();
    }

    /**
     * P-194: the most the given bookings take on one day of the asked period (a booking counts on
     * every day it covers, both ends inclusive, clipped to the period). Two bookings that overlap
     * the period but not each other do not add up.
     *
     * @param  Collection<int, RentalBooking>  $bookings  as returned by {@see find()}
     */
    public static function peakTaken(Collection $bookings, CarbonInterface $from, CarbonInterface $to): int
    {
        $edges = [];
        foreach ($bookings as $booking) {
            $start = max($booking->date_from->toDateString(), $from->toDateString());
            $end = min($booking->date_to->toDateString(), $to->toDateString());
            if ($start > $end) {
                continue;
            }
            $after = $booking->date_to->toDateString() > $to->toDateString()
                ? null
                : $booking->date_to->copy()->addDay()->toDateString();
            $edges[$start] = ($edges[$start] ?? 0) + (int) $booking->quantity;
            if ($after !== null) {
                $edges[$after] = ($edges[$after] ?? 0) - (int) $booking->quantity;
            }
        }
        ksort($edges);

        $now = 0;
        $peak = 0;
        foreach ($edges as $delta) {
            $now += $delta;
            $peak = max($peak, $now);
        }

        return $peak;
    }
}
