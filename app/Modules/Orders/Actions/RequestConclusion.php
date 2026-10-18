<?php

namespace App\Modules\Orders\Actions;

use App\Modules\Orders\Labels\ProductNameLabel;
use App\Modules\Rental\Availability\BookingConflicts;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\RentalBooking;
use App\Modules\Rental\Models\RentalShopSetting;
use App\Modules\Rental\ShopTime;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * P-342 / ADR 0010 item 4: "an order comes to the manager with a ready conclusion - item X is taken on
 * 12-15.07, free on those dates: Y, Z". The system prepares it; the manager reads it on the card of the
 * order and decides. It is for the manager ALONE: nothing of it is ever sent to the visitor.
 *
 * "Taken" is the manager form's own word for it: another live booking of the model overlaps the dates
 * ({@see BookingConflicts::find()}, requests of strength 0 included - the detector counts every live
 * booking, as it does on the form). The numbers are the form's too: how many the overlapping bookings
 * took at their busiest day ({@see BookingConflicts::peakTaken()}) and, when the model has an entered
 * capacity, how many the shop has.
 *
 * Where to look for a replacement: the products tied to the model by hand (cross, then up), then the
 * other models of its category, published and rentable. A candidate is "free on those dates" when it
 * has no overlapping booking at all, or - its capacity being known - when the capacity less the
 * busiest day still covers the quantity asked. A candidate with no entered capacity and an overlapping
 * booking is NOT offered: nothing says how many are left.
 */
final class RequestConclusion
{
    /** At most this many replacements are named: a conclusion is read in a glance. */
    public const ALTERNATIVES = 5;

    /** The most the sentence may be: it is stored in `order_events.note`, a varchar(255). */
    public const MAX_LENGTH = 255;

    public function __construct(private readonly BookingConflicts $conflicts = new BookingConflicts) {}

    /**
     * The sentence for one rental line, or null when the model is not taken on those dates.
     */
    public function sentence(RentalBooking $line, int $exceptOrderId): ?string
    {
        $product = CatalogueProduct::query()->find($line->catalogue_product_id);
        $from = $line->date_from;
        $to = $line->date_to;
        $asked = (int) $line->quantity;

        $taken = $this->conflicts->find($product->id, $from, $to, $exceptOrderId);
        if ($taken->isEmpty()) {
            return null;
        }

        $busy = BookingConflicts::peakTaken($taken, $from, $to);
        $capacity = $product->capacity();
        $head = 'Позиція «'.ProductNameLabel::of($product).'» зайнята '.ShopTime::span($from, $to, RentalShopSetting::TERM_YEAR_ONCE)
            .' (просять '.$asked.', у цей період вже '.$busy.($capacity === null ? '' : ' з '.$capacity).').';

        $free = $this->freeOn($product, $from, $to, $asked, $exceptOrderId);
        for ($count = count($free); $count >= 0; $count--) {
            $tail = $count === 0
                ? ($free === [] ? ' Вільних замін на ці дати не знайдено.' : ' Заміни є, але в примітку не вмістились.')
                : ' Вільні на ці дати: '.implode(', ', array_slice($free, 0, $count)).'.';
            if (mb_strlen($head.$tail) <= self::MAX_LENGTH) {
                return $head.$tail;
            }
        }

        return mb_substr($head, 0, self::MAX_LENGTH - 1).'…';
    }

    /** @return list<string> names of the replacements free on the dates, hand-tied first, at most {@see self::ALTERNATIVES} */
    private function freeOn(CatalogueProduct $product, CarbonInterface $from, CarbonInterface $to, int $asked, int $exceptOrderId): array
    {
        $tied = DB::table('catalogue_product_relations')->where('catalogue_product_id', $product->id)
            ->orderByRaw("kind = 'cross' DESC")->orderBy('id')->pluck('related_product_id')->all();
        $sameCategory = $product->catalogue_category_id === null ? [] : DB::table('catalogue_products')
            ->where('catalogue_category_id', $product->catalogue_category_id)->orderBy('id')->pluck('id')->all();

        $ids = array_values(array_diff(array_unique([...$tied, ...$sameCategory]), [$product->id]));
        $candidates = CatalogueProduct::query()->with('translations')->whereIn('id', $ids)
            ->where('is_published', true)->where('is_rentable', true)->get()->keyBy('id');

        $names = [];
        foreach ($ids as $id) {
            $candidate = $candidates->get($id);
            if ($candidate === null) {
                continue;
            }
            $overlapping = $this->conflicts->find($candidate->id, $from, $to, $exceptOrderId);
            $capacity = $candidate->capacity();
            $free = $overlapping->isEmpty()
                ? ($capacity === null || $capacity >= $asked)
                : ($capacity !== null && $capacity - BookingConflicts::peakTaken($overlapping, $from, $to) >= $asked);
            if ($free) {
                $names[] = ProductNameLabel::of($candidate);
                if (count($names) === self::ALTERNATIVES) {
                    break;
                }
            }
        }

        return $names;
    }
}
