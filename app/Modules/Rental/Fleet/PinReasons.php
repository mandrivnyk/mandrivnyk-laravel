<?php

namespace App\Modules\Rental\Fleet;

use App\Modules\Orders\Numbering\OrderNumber;
use App\Modules\Rental\Actions\PinUnit;
use App\Modules\Rental\Enums\BookingStatus;
use App\Modules\Rental\Enums\FleetUnitStatus;
use App\Modules\Rental\Enums\OccupancyCause;
use App\Modules\Rental\Labels\BookingStatusLabel;
use App\Modules\Rental\Models\FleetUnit;
use App\Modules\Rental\Models\Occupancy;
use App\Modules\Rental\Models\RentalBooking;
use App\Modules\Rental\ShopTime;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * P-121: why a unit cannot be pinned to a booking, in words. Only reads. The rules themselves are
 * {@see PinUnit}'s; this says aloud what that action would refuse, so the
 * manager sees a reason instead of a missing button.
 */
final class PinReasons
{
    public function __construct(private readonly UnitAvailability $availability) {}

    /** The reason the booking takes no unit at all, or null when it can take one. */
    public function whyBookingTakesNone(RentalBooking $booking): ?string
    {
        if (in_array($booking->status, [BookingStatus::Cancelled, BookingStatus::Returned], true)) {
            return __('Бронь «:status»: закріплювати нема за чим.', ['status' => BookingStatusLabel::label($booking->status)]);
        }
        if ($booking->product !== null && ! $booking->product->tracks_units) {
            return __('Цю модель не ведуть поштучно: закріплювати нема що.');
        }

        return null;
    }

    /**
     * Units of the booked model that can be pinned now, and a sentence for each that cannot.
     *
     * @return array{free: Collection<int, FleetUnit>, refused: array<int, string>}
     */
    public function forBooking(RentalBooking $booking): array
    {
        $free = $this->availability->freeFor($booking->catalogue_product_id, $booking->date_from, $booking->date_to, $booking->pickup_location_id);
        $freeIds = $free->pluck('id')->all();
        $others = FleetUnit::query()->where('catalogue_product_id', $booking->catalogue_product_id)
            ->whereNotIn('id', $freeIds)->orderBy('inventory_no')->get();

        $holders = Occupancy::query()
            ->whereIn('fleet_unit_id', $others->where('status', FleetUnitStatus::Ready)->pluck('id'))
            ->whereNull('actual_to')->get()
            ->filter(fn (Occupancy $o) => ($o->cause !== OccupancyCause::Booking && $o->actual_from !== null)
                || ($o->planned_from->lte($booking->date_to)
                && ($o->planned_to->gte($booking->date_from) || ($o->actual_from !== null && $o->planned_to->lt(ShopTime::today())))))
            ->groupBy('fleet_unit_id');
        $orderNumbers = DB::table('rental_bookings')->join('orders', 'orders.id', '=', 'rental_bookings.order_id')
            ->whereIn('rental_bookings.id', $holders->flatten()->pluck('booking_id')->filter()->unique())
            ->pluck('orders.number', 'rental_bookings.id');

        $refused = [];
        foreach ($others as $unit) {
            $refused[$unit->id] = $unit->status !== FleetUnitStatus::Ready
                ? __(':no: поки не готова (:status); коли буде готова — невідомо.', ['no' => $unit->inventory_no, 'status' => $this->statusWord($unit->status)])
                : ($holders->has($unit->id)
                    ? __(':no: зайнята — :who.', ['no' => $unit->inventory_no, 'who' => $this->who($booking, $holders->get($unit->id), $orderNumbers)])
                    : __(':no: лежить не в пункті видачі цієї броні або в пункті, що не видає клієнтам.', ['no' => $unit->inventory_no]));
        }

        return ['free' => $free, 'refused' => $refused];
    }

    private function statusWord(FleetUnitStatus $status): string
    {
        return match ($status) {
            FleetUnitStatus::Ready => __('готова'),
            FleetUnitStatus::Cleaning => __('чиститься'),
            FleetUnitStatus::Recompleting => __('доукомплектовується'),
            FleetUnitStatus::Repair => __('у ремонті'),
            FleetUnitStatus::WrittenOff => __('списана'),
        };
    }

    private function who(RentalBooking $booking, $rows, $orderNumbers): string
    {
        $parts = $rows->map(function (Occupancy $row) use ($booking, $orderNumbers): string {
            if ($row->booking_id === $booking->id) {
                return __('уже закріплена за цією бронню');
            }
            if (in_array($row->cause, OccupancyCause::transit(), true)) {
                return $row->cause === OccupancyCause::TransitOut ? __('у дорозі до клієнта') : __('у дорозі від клієнта');
            }
            if ($row->cause !== OccupancyCause::Booking || $row->booking_id === null) {
                return __('не під бронь (обслуговування)');
            }
            $number = OrderNumber::format($orderNumbers->get($row->booking_id) !== null ? (int) $orderNumbers->get($row->booking_id) : null);
            $state = $row->actual_from !== null ? __('видана') : __('закріплена');

            return $state.' '.__('за бронню #:id', ['id' => $row->booking_id]).($number !== null ? ' ('.__('замовлення :number', ['number' => $number]).')' : '');
        });

        return $parts->isEmpty() ? __('на ці дати') : $parts->unique()->implode('; ');
    }
}
