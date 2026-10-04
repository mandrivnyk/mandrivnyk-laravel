<?php

namespace App\Modules\Rental\Fleet;

use Illuminate\Support\Facades\DB;

/**
 * P-101: the hint next to a model on the fleet screen. For each model, the
 * most units of it that were booked on one and the same day, over all
 * migrated bookings. A hint, not data: it says "at least this many existed at
 * some point", never "this many exist now". Nothing here is ever written.
 *
 * Measured 2026-10-04 on 3 788 bookings: 151 models, sum of peaks 707, from 1
 * (30 models) to 50. The 173 bookings without a model are not counted.
 *
 * The busiest day of a model is always the start day of some booking (the
 * load only rises on a start), so it is enough to take each booking's
 * `date_from` and sum the quantity of every booking of the same model that
 * covers that day, both ends inclusive. Cancelled bookings never held a unit.
 */
class HistoricalPeak
{
    /** @var array<int, int>|null read once per request (scoped binding) */
    private ?array $peaks = null;

    /**
     * @return array<int, int> catalogue_product_id => peak
     */
    public function all(): array
    {
        return $this->peaks ??= $this->measure();
    }

    /**
     * @return array<int, int>
     */
    private function measure(): array
    {
        // One row per (model, start day): several bookings often start on the
        // same day, and joining them undeduplicated would count each one's
        // quantity once per twin.
        $days = DB::table('rental_bookings')
            ->whereNotNull('catalogue_product_id')
            ->where('status', '!=', 'cancelled')
            ->select('catalogue_product_id', 'date_from')
            ->distinct();

        $perDay = DB::query()->fromSub($days, 'day')
            ->join('rental_bookings as b', function ($join) {
                $join->on('b.catalogue_product_id', '=', 'day.catalogue_product_id')
                    ->whereColumn('day.date_from', '>=', 'b.date_from')
                    ->whereColumn('day.date_from', '<=', 'b.date_to');
            })
            ->where('b.status', '!=', 'cancelled')
            ->groupBy('day.catalogue_product_id', 'day.date_from')
            ->selectRaw('day.catalogue_product_id as product_id, day.date_from as day_from, sum(b.quantity) as load_on_day');

        return DB::query()->fromSub($perDay, 'per_day')
            ->groupBy('product_id')
            ->selectRaw('product_id, max(load_on_day) as peak')
            ->pluck('peak', 'product_id')
            ->map(fn ($peak) => (int) $peak)
            ->all();
    }
}
