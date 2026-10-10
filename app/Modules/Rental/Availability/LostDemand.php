<?php

namespace App\Modules\Rental\Availability;

use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\RentalLostDemand;
use Carbon\CarbonInterface;

/**
 * P-194 / ADR 0010 item 5: the collision that was shown is remembered, so the owner can see what
 * the shop lacked. This only records; nothing here refuses anything.
 *
 * WHAT IS RECORDED. A view on the order form where the model is known to be short: the asked
 * quantity plus what the live bookings of the same period already take at their busiest day
 * ({@see BookingConflicts::peakTaken()}, the very bookings the form lists) is more than the
 * model's capacity ({@see CatalogueProduct::capacity()}). Shortfall = asked + taken - capacity.
 * A capacity that is unknown (`null`) records nothing: "we do not know how many we have" is not
 * "we lack". A mere overlap with a booking is still SHOWN, as before, but is not demand lost
 * while the fleet has room.
 *
 * WHAT IS NOT A LOSS. A line already saved and unchanged is not a view of a new demand, so the
 * form does not call this for it. When the manager then saves a booking of the model over the
 * period ({@see settle()}), the rows become `booked`: the collision was shown and the booking
 * was made anyway. The report counts only `open`. What cannot be told: a manager who saw the
 * shortfall and left without saving may have moved the client elsewhere or simply closed the
 * tab; `open` means "shown, and no booking of the model followed", no more.
 *
 * FOLDING (one row, not one per keystroke). A view belongs to the row of the same manager and the
 * same model that is still `open` or `cleared` and either (a) was last seen within the last
 * {@see FOLD_MINUTES} minutes, whatever the dates (the manager is still changing them), or
 * (b) has exactly the same period and was last seen today (the manager came back to the same
 * dates). The row is overwritten with the latest numbers, so it always tells the LAST view: a
 * shortfall that disappeared after a change of dates makes the row `cleared`, and returns it to
 * `open` if the shortfall comes back. A view of the same dates an hour or more later, on the same
 * day, still folds (b); the next day it is a new row. Two clients of one manager on one model
 * within the hour fold into one: the count errs on the low side on purpose.
 */
final class LostDemand
{
    public const FOLD_MINUTES = 60;

    public const SETTLE_HOURS = 24;

    public const OPEN = 'open';

    public const CLEARED = 'cleared';

    public const BOOKED = 'booked';

    public function note(int $actorId, CatalogueProduct $product, CarbonInterface $from, CarbonInterface $to, int $asked, ?int $exceptOrderId = null): void
    {
        $capacity = $product->capacity();
        if ($capacity === null || $asked < 1) {
            return;
        }

        $taken = BookingConflicts::peakTaken(
            (new BookingConflicts)->find($product->id, $from, $to, $exceptOrderId),
            $from,
            $to,
        );
        $shortfall = max(0, $asked + $taken - $capacity);
        $now = now();

        $row = RentalLostDemand::query()
            ->where('actor_id', $actorId)
            ->where('catalogue_product_id', $product->id)
            ->whereIn('outcome', [self::OPEN, self::CLEARED])
            ->where(fn ($q) => $q
                ->where('last_seen_at', '>=', $now->copy()->subMinutes(self::FOLD_MINUTES))
                ->orWhere(fn ($q) => $q
                    ->whereDate('date_from', $from->toDateString())
                    ->whereDate('date_to', $to->toDateString())
                    ->where('last_seen_at', '>=', $now->copy()->startOfDay())))
            ->orderByDesc('last_seen_at')
            ->first();

        if ($row === null && $shortfall === 0) {
            return;
        }

        $values = [
            'date_from' => $from->toDateString(),
            'date_to' => $to->toDateString(),
            'asked' => $asked,
            'taken' => $taken,
            'capacity' => $capacity,
            'shortfall' => $shortfall,
            'outcome' => $shortfall > 0 ? self::OPEN : self::CLEARED,
        ];

        if ($row === null) {
            RentalLostDemand::create($values + [
                'catalogue_product_id' => $product->id,
                'actor_id' => $actorId,
                'first_seen_at' => $now,
                'last_seen_at' => $now,
            ]);

            return;
        }

        $row->fill($values + ['last_seen_at' => $now])->save();
    }

    /**
     * A booking of the model over the period was saved by the same manager: the open rows of the
     * last {@see SETTLE_HOURS} hours whose period meets it were not lost, the booking was made.
     */
    public function settle(int $actorId, int $productId, CarbonInterface $from, CarbonInterface $to): int
    {
        return RentalLostDemand::query()
            ->where('actor_id', $actorId)
            ->where('catalogue_product_id', $productId)
            ->where('outcome', self::OPEN)
            ->where('last_seen_at', '>=', now()->subHours(self::SETTLE_HOURS))
            ->whereDate('date_from', '<=', $to->toDateString())
            ->whereDate('date_to', '>=', $from->toDateString())
            ->update(['outcome' => self::BOOKED, 'updated_at' => now()]);
    }
}
