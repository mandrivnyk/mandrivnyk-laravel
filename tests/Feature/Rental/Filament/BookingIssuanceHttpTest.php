<?php

namespace Tests\Feature\Rental\Filament;

use App\Enums\UserRole;
use App\Models\User;
use App\Modules\Rental\Enums\BookingStatus;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Filament\Resources\Bookings\BookingIssuanceResource;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\RentalBooking;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesRealOrder;
use Tests\TestCase;

/**
 * P-138: the issue-and-return list opened by a real HTTP request. It is the only page of the resource:
 * create and edit are closed on purpose, which is shown three ways below (no page registered, no route,
 * and the full-access role is refused too, so the 404 is not a side effect of a missing role).
 */
class BookingIssuanceHttpTest extends TestCase
{
    use CreatesRealOrder;
    use RefreshDatabase;

    private function booking(): RentalBooking
    {
        $location = Location::create(['code' => 'main', 'name' => 'Магазин', 'role' => LocationRole::Customer, 'address' => 'Kyiv', 'is_active' => true]);
        $tent = CatalogueProduct::create(['slug' => 'tent-a', 'servicing_days' => 1, 'tracks_units' => true]);

        return RentalBooking::create([
            'order_id' => $this->realOrderId(), 'catalogue_product_id' => $tent->id,
            'quantity' => 1, 'date_from' => '2026-10-05', 'date_to' => '2026-10-07',
            'billed_days' => 1, 'is_weekend' => false, 'unit_price' => 1, 'total_price' => 1,
            'status' => BookingStatus::Issued, 'channel' => 'site',
            'pickup_location_id' => $location->id, 'return_location_id' => $location->id,
        ]);
    }

    public function test_the_full_access_role_opens_the_list_and_opening_changes_nothing(): void
    {
        $booking = $this->booking();
        $before = DB::table('rental_bookings')->get()->toJson();
        $events = [DB::table('fleet_unit_events')->count(), DB::table('rental_booking_events')->count(), DB::table('occupancies')->count()];

        $this->actingAs(User::factory()->fullAccess()->create());
        $this->get(BookingIssuanceResource::getUrl('index'))->assertOk()->assertSee('tent-a');

        $this->assertSame($before, DB::table('rental_bookings')->get()->toJson());
        $this->assertSame($events, [DB::table('fleet_unit_events')->count(), DB::table('rental_booking_events')->count(), DB::table('occupancies')->count()]);
        $this->assertSame(BookingStatus::Issued, $booking->fresh()->status);
    }

    public function test_everybody_else_gets_403(): void
    {
        $this->booking();
        $users = [
            'not staff' => User::factory()->create(),
            'not staff, full role' => User::factory()->create(['role' => UserRole::FullAccess]),
            'staff, no role' => User::factory()->staff()->create(),
            'staff, catalogue only' => User::factory()->staff()->create(['role' => UserRole::CatalogueOnly]),
        ];

        foreach ($users as $who => $user) {
            $this->actingAs($user);
            $this->get(BookingIssuanceResource::getUrl('index'))->assertForbidden();
            if ($user->is_staff) {
                $this->assertFalse(BookingIssuanceResource::canViewAny(), $who);
            }
        }
    }

    public function test_create_and_edit_are_closed_on_purpose_even_for_the_full_access_role(): void
    {
        $booking = $this->booking();
        $this->actingAs(User::factory()->fullAccess()->create());

        $this->assertSame(['index'], array_keys(BookingIssuanceResource::getPages()), 'the resource declares no create or edit page');
        $this->get('/admin/booking-issuance')->assertOk();
        $this->get('/admin/booking-issuance/create')->assertNotFound();
        $this->get("/admin/booking-issuance/{$booking->id}/edit")->assertNotFound();
        $this->get("/admin/booking-issuance/{$booking->id}")->assertNotFound();

        $this->assertFalse(BookingIssuanceResource::canCreate());
        $this->assertFalse(BookingIssuanceResource::canEdit($booking));
        $this->assertFalse(BookingIssuanceResource::canDelete($booking));
        $this->assertFalse(BookingIssuanceResource::canDeleteAny());
        $this->assertFalse(auth()->user()->can('create', RentalBooking::class), 'the policy agrees with the resource');
        $this->assertFalse(auth()->user()->can('update', $booking));
        $this->assertFalse(auth()->user()->can('delete', $booking));
        $this->assertSame(1, RentalBooking::count());
    }
}
