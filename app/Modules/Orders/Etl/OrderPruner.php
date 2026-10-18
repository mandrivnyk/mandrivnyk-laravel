<?php

namespace App\Modules\Orders\Etl;

use App\Modules\Legacy\Etl\VanishedFromSource;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * P-333: the owner's word ("прибирати", 2026-10-18) applied to orders the source no longer gives.
 * {@see VanishedFromSource} says an order holds money and history and goes only on that word; this is
 * the one place where it goes, and it is built so that it can never take a row nobody named:
 *
 *  - the caller passes the `legacy_id` list by hand; there is no "all that vanished" mode and no
 *    predicate on state;
 *  - every named id must be an order of ours, with a legacy_id, and the source must no longer select it
 *    (an id the source still gives is refused: that would be deleting a live order);
 *  - the order must hold nothing besides its items, bookings and events: a deposit, a client event, an
 *    occupancy, a booking event, price change, offer or refund, an item of another order pointing at
 *    its booking, or an event without a legacy_id (a note of our own people) refuses the whole run;
 *  - removal is explicit and counted per table, never left to ON DELETE CASCADE, in one transaction.
 *
 * Ids and counts only: no name, address, phone or comment passes through here.
 */
class OrderPruner
{
    /** table => what it holds for the named orders, used both for the plan and for the refusal. */
    private const HOLDERS = [
        'deposits' => 'order_id',
        'client_events' => 'order_id',
    ];

    private const BY_BOOKING = ['occupancies', 'rental_booking_events', 'rental_booking_price_changes', 'rental_booking_offers', 'rental_booking_refunds'];

    public function __construct(private readonly LegacyOrderSource $legacy) {}

    /**
     * @param  list<int>  $legacyIds
     */
    public function run(array $legacyIds, bool $apply): OrderPruneResult
    {
        $legacyIds = array_values(array_unique(array_map('intval', $legacyIds)));
        sort($legacyIds);
        if ($legacyIds === []) {
            throw new RuntimeException('P-333: no legacy_id given; nothing is removed unless the ids are named by hand.');
        }

        $result = new OrderPruneResult;
        $result->requested = $legacyIds;

        $rows = DB::table('orders')->whereIn('legacy_id', $legacyIds)->get(['id', 'legacy_id', 'site', 'total_amount']);
        $found = $rows->pluck('legacy_id')->map(fn ($v) => (int) $v)->all();
        $result->notOurs = array_values(array_diff($legacyIds, $found));
        $result->stillInSource = array_values(array_intersect($legacyIds, $this->legacy->orders()->pluck('id')->map(fn ($v) => (int) $v)->all()));
        $result->notProkat = $rows->where('site', '!=', 'prokat')->pluck('legacy_id')->map(fn ($v) => (int) $v)->values()->all();

        $orderIds = $rows->pluck('id')->all();
        $bookingIds = DB::table('rental_bookings')->whereIn('order_id', $orderIds)->pluck('id')->all();

        foreach (self::HOLDERS as $table => $column) {
            $n = DB::table($table)->whereIn($column, $orderIds)->count();
            $n > 0 && $result->held[$table] = $n;
        }
        foreach (self::BY_BOOKING as $table) {
            $n = DB::table($table)->whereIn('booking_id', $bookingIds)->count();
            $n > 0 && $result->held[$table] = $n;
        }
        $n = DB::table('order_items')->whereIn('rental_booking_id', $bookingIds)->whereNotIn('order_id', $orderIds)->count();
        $n > 0 && $result->held['order_items (of another order)'] = $n;
        $n = DB::table('order_events')->whereIn('order_id', $orderIds)->whereNull('legacy_id')->count();
        $n > 0 && $result->held['order_events without legacy_id'] = $n;

        $result->before = $this->counts($orderIds, $bookingIds);
        $result->moneyBefore = (string) DB::table('orders')->whereIn('id', $orderIds)->sum('total_amount');

        if ($result->refused()) {
            return $result;
        }

        if (! $apply) {
            return $result;
        }

        DB::transaction(function () use ($result, $orderIds, $bookingIds) {
            $result->removed['order_events'] = DB::table('order_events')->whereIn('order_id', $orderIds)->delete();
            $result->removed['order_items'] = DB::table('order_items')->whereIn('order_id', $orderIds)->delete();
            $result->removed['rental_bookings'] = DB::table('rental_bookings')->whereIn('id', $bookingIds)->delete();
            $result->removed['orders'] = DB::table('orders')->whereIn('id', $orderIds)->delete();

            // What the database would have taken silently had we not removed it ourselves must be zero by now.
            if ($result->removed !== [
                'order_events' => $result->before['order_events'],
                'order_items' => $result->before['order_items'],
                'rental_bookings' => $result->before['rental_bookings'],
                'orders' => $result->before['orders'],
            ]) {
                throw new RuntimeException('P-333: the removed counts differ from the planned ones; rolled back.');
            }
        });

        $result->applied = true;
        $result->after = $this->counts($orderIds, $bookingIds);

        return $result;
    }

    /**
     * @param  list<int>  $orderIds
     * @param  list<int>  $bookingIds
     * @return array<string, int>
     */
    private function counts(array $orderIds, array $bookingIds): array
    {
        return [
            'orders' => DB::table('orders')->whereIn('id', $orderIds)->count(),
            'order_items' => DB::table('order_items')->whereIn('order_id', $orderIds)->count(),
            'rental_bookings' => DB::table('rental_bookings')->whereIn('id', $bookingIds)->count(),
            'order_events' => DB::table('order_events')->whereIn('order_id', $orderIds)->count(),
        ];
    }
}
