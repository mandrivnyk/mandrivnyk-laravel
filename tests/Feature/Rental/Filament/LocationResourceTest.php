<?php

namespace Tests\Feature\Rental\Filament;

use App\Models\User;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Filament\Resources\Locations\Pages\CreateLocation;
use App\Modules\Rental\Filament\Resources\Locations\Pages\EditLocation;
use App\Modules\Rental\Filament\Resources\Locations\Pages\ListLocations;
use App\Modules\Rental\Models\Location;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * docs/tasks/P-04-rental-catalogue-admin.md, item 1: the simplest resource,
 * built first as a check on the wiring.
 */
class LocationResourceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(User::factory()->create());
    }

    private function makeLocation(array $overrides = []): Location
    {
        static $sequence = 0;
        $sequence++;

        return Location::create(array_merge([
            'code' => "loc-{$sequence}",
            'name' => "Location {$sequence}",
            'role' => LocationRole::Customer,
            'address' => 'Kyiv, Velyka Vasylkivska 1',
            'is_active' => true,
        ], $overrides));
    }

    public function test_the_list_page_renders(): void
    {
        $this->makeLocation();
        $this->makeLocation();
        $this->makeLocation();

        Livewire::test(ListLocations::class)->assertSuccessful();
    }

    public function test_creating_a_location_saves_a_record(): void
    {
        Livewire::test(CreateLocation::class)
            ->fillForm([
                'code' => 'kyiv-hq',
                'name' => 'Kyiv HQ',
                'role' => LocationRole::Customer->value,
                'address' => 'Kyiv, Velyka Vasylkivska 1',
                'is_active' => true,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('locations', [
            'code' => 'kyiv-hq',
            'role' => LocationRole::Customer->value,
            'is_active' => 1,
        ]);
    }

    public function test_editing_a_location_updates_it(): void
    {
        $location = $this->makeLocation([
            'code' => 'old-code',
            'role' => LocationRole::Storage,
        ]);

        Livewire::test(EditLocation::class, ['record' => $location->getRouteKey()])
            ->fillForm([
                'code' => 'new-code',
                'role' => LocationRole::Customer->value,
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('new-code', $location->fresh()->code);
        $this->assertSame(LocationRole::Customer, $location->fresh()->role);
    }

    public function test_legacy_id_is_not_editable(): void
    {
        $location = $this->makeLocation(['legacy_id' => 42]);

        Livewire::test(EditLocation::class, ['record' => $location->getRouteKey()])
            ->fillForm(['legacy_id' => 999])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(42, $location->fresh()->legacy_id);
    }
}
