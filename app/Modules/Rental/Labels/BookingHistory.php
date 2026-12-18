<?php

namespace App\Modules\Rental\Labels;

use App\Modules\Rental\Models\RentalBooking;
use App\Modules\Rental\Models\RentalBookingEvent;
use App\Modules\Rental\ShopTime;

/**
 * P-235: what happened to a booking, in words, from the events already written (ADR 0013).
 *
 * `rental_booking_events` is a journal of transitions, not of kinds: it has no `type` column, so a line says
 * which state the booking went from and to, who did it, when, and the note as the action wrote it. The words
 * of the states are {@see BookingStatusLabel}'s, not a second copy. Nothing is written here, nothing is derived
 * from a note's text.
 *
 * An empty journal is not "nothing happened": the 3 788 migrated bookings have no events at all (measured
 * 2026-10-12), because the old site wrote none. The sentence says so (P-107: empty means unknown, never zero).
 * Offers, answers and refunds are order events, not booking events; the closing line sends the reader there
 * instead of merging two journals (P-235).
 */
final class BookingHistory
{
    public const NO_ACTOR = 'автора не записано';

    public const NO_STATE = '—';

    public const SAME_STATE = 'стан не змінився: ';

    public const EMPTY_MIGRATED = 'Бронь перенесена зі старого сайту, і запису її дій тут немає. Це не означає, що з нею нічого не сталося: що було зі старим замовленням, дивіться в його журналі на картці замовлення.';

    public const EMPTY_OWN = 'Жодної дії по цій броні в журналі ще не записано.';

    public const ELSEWHERE = 'Пропозиції заміни, відповіді клієнта й повернення грошей записуються в журналі замовлення, на його картці.';

    /** @return list<string> one sentence per event, oldest first; a single sentence about the emptiness when there are none */
    public static function lines(RentalBooking $booking): array
    {
        $events = $booking->events;

        if ($events->isEmpty()) {
            return [__($booking->legacy_id !== null ? self::EMPTY_MIGRATED : self::EMPTY_OWN)];
        }

        return $events->sortBy(fn (RentalBookingEvent $e) => [$e->occurred_at?->getTimestamp(), $e->id])
            ->map(fn (RentalBookingEvent $e): string => self::line($e))->values()->all();
    }

    public static function line(RentalBookingEvent $event): string
    {
        $change = self::change($event);

        $parts = [
            ShopTime::format($event->occurred_at) ?? __('час не записано'),
            $event->actor?->name ?? __(self::NO_ACTOR),
            $change,
        ];
        if ($event->note !== null && $event->note !== '') {
            $parts[] = $event->note;
        }

        return implode(' · ', $parts);
    }

    /** P-280: the transition of one event in words, for the journals screen as well; the same words as {@see line()}. */
    public static function change(RentalBookingEvent $event): string
    {
        $to = BookingStatusLabel::label($event->to_status);

        return match (true) {
            $event->from_status === null => self::NO_STATE.' → '.$to,
            $event->from_status === $event->to_status => __('стан не змінився').': '.$to,
            default => BookingStatusLabel::label($event->from_status).' → '.$to,
        };
    }
}
