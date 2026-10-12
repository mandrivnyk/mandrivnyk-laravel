<?php

namespace Tests\Feature\Rental\Filament;

use App\Models\User;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Filament\Resources\Locations\LocationResource;
use App\Modules\Rental\Models\Location;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * P-138: list and create of locations opened by a real HTTP request (the edit page is covered in
 * LocationDeletionGuardTest). The resource has no role check of its own: the panel's gate (a role with a
 * power, P-249) is the only one, so the refused side here is the user without a role.
 */
class LocationHttpTest extends TestCase
{
    use RefreshDatabase;

    private function location(): Location
    {
        return Location::create(['code' => 'main', 'name' => 'Магазин', 'role' => LocationRole::Customer, 'address' => 'Kyiv', 'is_active' => true]);
    }

    public function test_a_staff_user_opens_list_create_and_edit_and_opening_changes_nothing(): void
    {
        $location = $this->location();
        $before = DB::table('locations')->get()->toJson();

        $this->actingAs(User::factory()->staff()->create());
        $this->get(LocationResource::getUrl('index'))->assertOk()->assertSee('Магазин');
        $this->get(LocationResource::getUrl('create'))->assertOk();
        $this->get(LocationResource::getUrl('edit', ['record' => $location]))->assertOk();

        $this->assertSame($before, DB::table('locations')->get()->toJson());
    }

    public function test_a_user_without_a_role_gets_403_on_every_page(): void
    {
        $location = $this->location();

        $this->actingAs(User::factory()->create());
        $this->get(LocationResource::getUrl('index'))->assertForbidden();
        $this->get(LocationResource::getUrl('create'))->assertForbidden();
        $this->get(LocationResource::getUrl('edit', ['record' => $location]))->assertForbidden();
        $this->assertSame(1, Location::count());
    }

    public function test_a_guest_is_sent_to_the_login(): void
    {
        $this->get(LocationResource::getUrl('index'))->assertRedirect('/admin/login');
    }
}
