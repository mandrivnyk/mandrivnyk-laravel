<?php

namespace Tests\Feature\Rental;

use App\Models\User;
use App\Modules\Rental\Enums\BookingStatus;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Filament\Resources\Bookings\Pages\ListBookingIssuance;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\RentalBooking;
use Filament\Actions\ActionGroup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\CreatesRealOrder;
use Tests\TestCase;

/**
 * P-189: the issuance row fits the screen without losing anything. The nine actions are still there
 * (two in the row, seven under one button), the eleven columns are still there and none is hidden
 * by default, so the first cancellation is seen without anyone switching a column on.
 */
class IssuanceRowFitsTest extends TestCase
{
    use CreatesRealOrder;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // P-673: as a member of staff with no language of his own sees the panel. The labels are
        // `__()` now, and this test builds the screen WITHOUT a request, so no middleware pins the
        // language and `app.locale` - `en`, the state nobody is ever in - would answer instead. Over
        // HTTP the panel pins it itself (SetAdminLocale), and `AdminLocaleTest` holds that `en` is
        // still what an untouched application says, so the pin stays here and not in `Tests\TestCase`.
        app()->setLocale((string) config('locales.default'));
    }

    private function booking(BookingStatus $status): RentalBooking
    {
        $location = Location::create(['code' => 'main', 'name' => 'Магазин', 'role' => LocationRole::Customer, 'address' => 'Kyiv', 'is_active' => true]);
        $tent = CatalogueProduct::create(['slug' => 'tent-a', 'servicing_days' => 1]);

        return RentalBooking::create([
            'order_id' => $this->realOrderId(), 'catalogue_product_id' => $tent->id, 'quantity' => 1,
            'date_from' => '2026-10-05', 'date_to' => '2026-10-07', 'billed_days' => 1, 'is_weekend' => false,
            'unit_price' => 1, 'total_price' => 1, 'status' => $status, 'channel' => 'site',
            'pickup_location_id' => $location->id, 'return_location_id' => $location->id,
        ]);
    }

    public function test_all_twelve_actions_exist_two_in_the_row_and_ten_under_one_button(): void
    {
        $this->actingAs(User::factory()->fullAccess()->create());
        $table = Livewire::test(ListBookingIssuance::class)->instance()->getTable();

        $this->assertEqualsCanonicalizing(
            ['issue', 'receive', 'dispatch', 'sendBack', 'confirmArrival', 'extend', 'pin', 'unpin', 'offer', 'answer', 'cancel', 'refund'],
            array_keys($table->getFlatActions()),
        );
        $row = array_values($table->getActions());
        $this->assertSame(['issue', 'receive'], [$row[0]->getName(), $row[1]->getName()]);
        $this->assertInstanceOf(ActionGroup::class, $row[2]);
        $this->assertCount(3, $row);
        $this->assertEqualsCanonicalizing(
            ['dispatch', 'sendBack', 'confirmArrival', 'extend', 'pin', 'unpin', 'offer', 'answer', 'cancel', 'refund'],
            array_map(fn ($a) => $a->getName(), array_values($row[2]->getActions())),
        );
    }

    public function test_all_eleven_columns_stay_and_none_is_hidden_by_default(): void
    {
        $this->actingAs(User::factory()->fullAccess()->create());
        $columns = Livewire::test(ListBookingIssuance::class)->instance()->getTable()->getColumns();

        $this->assertSame(
            ['id', 'order', 'product', 'quantity', 'date_from', 'date_to', 'status', 'cancel_reason', 'replacement', 'units', 'pinned'],
            array_keys($columns),
        );
        foreach ($columns as $name => $column) {
            $this->assertFalse($column->isToggledHiddenByDefault(), "{$name} is shown from the first visit");
        }
    }

    public function test_the_first_cancellation_is_on_the_page_in_a_column_that_costs_a_narrow_strip(): void
    {
        $this->actingAs(User::factory()->fullAccess()->create());
        $booking = $this->booking(BookingStatus::Cancelled);
        \DB::table('rental_booking_events')->insert([
            'booking_id' => $booking->id, 'to_status' => BookingStatus::Cancelled->value, 'note' => 'Хворий клієнт', 'location_id' => $booking->pickup_location_id, 'occurred_at' => now(),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $html = Livewire::test(ListBookingIssuance::class)->filterTable('status', 'cancelled')->html();
        $this->assertStringContainsString('Хворий клієнт', $html, 'no one switched the column on');
        $this->assertStringContainsString('adm-iss-rare', $html, 'and it carries the narrow-strip class');
    }

    public function test_without_any_cancellation_the_columns_are_still_there_with_a_dash(): void
    {
        $this->actingAs(User::factory()->fullAccess()->create());
        $this->booking(BookingStatus::Issued);

        $html = Livewire::test(ListBookingIssuance::class)->html();
        $this->assertStringContainsString('Причина скасування', $html);
        $this->assertStringContainsString('Заміна й гроші', $html);
    }
}
