<?php

namespace App\Modules\Rental\Availability;

use App\Modules\Rental\Enums\BookingStatus;
use App\Modules\Rental\Enums\FleetUnitStatus;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Enums\OccupancyCause;
use App\Modules\Rental\Models\FleetUnit;
use App\Modules\Rental\Models\Occupancy;
use App\Modules\Rental\Models\RentalBooking;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * P-102 / ADR 0010 / ADR 0011: models by days, in each cell how many units of
 * the model are taken by bookings. Only reads; nothing here refuses anything.
 *
 * What counts: every booking with a model that is not cancelled, returned ones
 * included. The migrated bookings are all `returned` (measured 2026-10-04: 3 788
 * of 3 788), so leaving them out would make the board empty; this is the same
 * reading `HistoricalPeak` takes. Both ends of a period are inclusive.
 *
 * What does not count: transit, servicing and transfer (`OccupancyCause`). The only rows
 * in `occupancies` are the ones P-103 writes at issue, so the board is bookings only, and
 * the page says so. Where a unit has been issued, its inventory number is shown beside
 * the count (the number is how the register names a unit).
 *
 * The denominator is the model's units that are not written off. A model with no
 * unit rows has `units === null`: unknown, never 0. A cell with more taken than
 * there are units is a fact for the manager, not a data error.
 *
 * Queries do not depend on the number of days or models: the bookings of the
 * window, the units grouped by model, the models that ever had a booking, and
 * the products with their translations (5 in all).
 */
final class OccupancyGrid
{
    /**
     * @return list<array{product_id: int, name: string, units: int|null, cells: array<string, array{load: int, over: bool, booking_ids: list<int>, unit_names: list<string>}>}>
     */
    public function build(CarbonImmutable $from, int $days, bool $onlyBusy = false): array
    {
        $to = $from->addDays($days - 1);
        $dates = [];
        for ($i = 0; $i < $days; $i++) {
            $dates[] = $from->addDays($i)->toDateString();
        }

        $bookings = $this->liveBookings()
            ->whereDate('date_from', '<=', $to->toDateString())
            ->whereDate('date_to', '>=', $from->toDateString())
            ->select(['rental_bookings.id', 'rental_bookings.catalogue_product_id', 'rental_bookings.quantity', 'rental_bookings.date_from', 'rental_bookings.date_to'])
            ->selectSub($this->assignedUnits(), 'unit_names')
            ->get()
            ->groupBy('catalogue_product_id');

        $units = FleetUnit::query()
            ->groupBy('catalogue_product_id')
            ->selectRaw('catalogue_product_id, sum(status != ?) as available', [FleetUnitStatus::WrittenOff->value])
            ->pluck('available', 'catalogue_product_id');

        $productIds = RentalBooking::query()->whereNotNull('catalogue_product_id')->distinct()->pluck('catalogue_product_id')
            ->merge($units->keys())->unique()->values();

        $products = CatalogueProduct::query()->whereIn('id', $productIds)->with('translations')->get()->keyBy('id');

        $rows = [];
        foreach ($productIds as $id) {
            $available = $units->has($id) ? (int) $units[$id] : null;
            $cells = [];
            $busy = false;
            foreach ($dates as $date) {
                $covering = ($bookings[$id] ?? collect())->filter(
                    fn (RentalBooking $b) => $b->date_from->toDateString() <= $date && $b->date_to->toDateString() >= $date
                );
                $load = (int) $covering->sum('quantity');
                $busy = $busy || $load > 0;
                $cells[$date] = [
                    'load' => $load,
                    'over' => $available !== null && $load > $available,
                    'booking_ids' => $covering->pluck('id')->all(),
                    'unit_names' => $covering->flatMap(fn (RentalBooking $b) => self::unitNames($b->unit_names))->unique()->sort()->values()->all(),
                ];
            }
            if ($onlyBusy && ! $busy) {
                continue;
            }
            $rows[] = ['product_id' => (int) $id, 'name' => $this->name($products[$id] ?? null, (int) $id), 'units' => $available, 'cells' => $cells];
        }

        usort($rows, fn (array $a, array $b) => [mb_strtolower($a['name']), $a['product_id']] <=> [mb_strtolower($b['name']), $b['product_id']]);

        return $rows;
    }

    /**
     * The bookings that make up one cell, with their orders.
     *
     * @return Collection<int, object>
     */
    public function bookingsOn(int $productId, CarbonImmutable $day): Collection
    {
        return $this->liveBookings()
            ->where('rental_bookings.catalogue_product_id', $productId)
            ->whereDate('rental_bookings.date_from', '<=', $day->toDateString())
            ->whereDate('rental_bookings.date_to', '>=', $day->toDateString())
            ->leftJoin('orders', 'orders.id', '=', 'rental_bookings.order_id')
            ->orderBy('rental_bookings.date_from')
            ->orderBy('rental_bookings.id')
            ->select(['rental_bookings.id', 'rental_bookings.order_id', 'rental_bookings.quantity', 'rental_bookings.date_from', 'rental_bookings.date_to', 'rental_bookings.status', 'orders.number as order_number'])
            ->selectSub($this->assignedUnits(), 'unit_names')
            ->get();
    }

    /**
     * P-103: the units issued under a booking, as a JSON array of inventory numbers, in the same
     * query as the booking (a correlated subquery): the name costs no query of its own. A booking
     * nobody issued has no row in `occupancies` and the subquery gives NULL.
     */
    private function assignedUnits()
    {
        return Occupancy::query()
            ->join('fleet_units', 'fleet_units.id', '=', 'occupancies.fleet_unit_id')
            ->whereColumn('occupancies.booking_id', 'rental_bookings.id')
            ->where('occupancies.cause', OccupancyCause::Booking->value)
            ->selectRaw('JSON_ARRAYAGG(fleet_units.inventory_no)');
    }

    /** @return list<string> */
    public static function unitNames(?string $json): array
    {
        return $json === null ? [] : array_values(array_map('strval', json_decode($json, true) ?: []));
    }

    private function liveBookings()
    {
        return RentalBooking::query()
            ->whereNotNull('rental_bookings.catalogue_product_id')
            ->where('rental_bookings.status', '!=', BookingStatus::Cancelled->value);
    }

    private function name(?CatalogueProduct $product, int $id): string
    {
        if ($product === null) {
            return "#{$id}";
        }

        return $product->translations->firstWhere('locale', 'ru')?->name
            ?? $product->translations->firstWhere('locale', 'uk')?->name
            ?? $product->slug;
    }
}
