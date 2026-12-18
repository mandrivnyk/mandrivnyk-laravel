<?php

namespace Tests\Feature\Rental\Filament;

use App\Models\User;
use App\Modules\Rental\Enums\FleetUnitStatus;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Filament\Resources\Locations\Pages\EditLocation;
use App\Modules\Rental\Filament\Resources\Locations\Pages\ListLocations;
use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\FleetUnit;
use App\Modules\Rental\Models\Location;
use Filament\Notifications\Notification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * docs/tasks/P-24-delete-guards.md, "Локація": seven RESTRICT relations —
 * `catalogue_variant_stocks`, `fleet_units.current_location_id`,
 * `fleet_unit_events`, `occupancies`, `rental_bookings.pickup_location_id`,
 * `rental_bookings.return_location_id`, `rental_booking_events`. All seven
 * are empty on the real data (measured on dev 2026-09-26), so nothing is
 * blocked there today — only fixtures can exercise the blocked path,
 * per the card's "база застосунку на читання" rule.
 */
class LocationDeletionGuardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // P-680: a Livewire test builds the panel WITHOUT its middleware, so nothing pins the
        // language and `app.locale` - `en` - answers `__()`. Over HTTP `SetAdminLocale` pins it
        // from the user, defaulting to `locales.default` (P-671/P-672); this is that same pin.
        app()->setLocale((string) config('locales.default'));

        $this->actingAs(User::factory()->create());
    }

    private function makeLocation(array $overrides = []): Location
    {
        static $n = 0;
        $n++;

        return Location::create(array_merge([
            'code' => "loc-{$n}",
            'name' => "Location {$n}",
            'role' => LocationRole::Customer,
            'address' => 'Київ, Велика Васильківська 1',
            'is_active' => true,
        ], $overrides));
    }

    private function makeProduct(): CatalogueProduct
    {
        static $n = 0;
        $n++;

        $category = CatalogueCategory::create(['sort' => $n, 'is_active' => true]);

        return CatalogueProduct::create([
            'catalogue_category_id' => $category->id,
            'slug' => "product-{$n}",
            'is_rentable' => true,
            'servicing_days' => 1, 'tracks_units' => true,
        ]);
    }

    private function holdWithFleetUnit(Location $location): void
    {
        FleetUnit::create([
            'catalogue_product_id' => $this->makeProduct()->id,
            'inventory_no' => 'INV-'.$location->id,
            'current_location_id' => $location->id,
            'status' => FleetUnitStatus::Ready,
            'acquired_at' => now()->toDateString(),
        ]);
    }

    public function test_a_location_held_by_a_fleet_unit_is_not_deleted_and_the_card_names_the_count(): void
    {
        $location = $this->makeLocation();
        $this->holdWithFleetUnit($location);

        Livewire::test(EditLocation::class, ['record' => $location->getRouteKey()])
            ->callAction('delete')
            ->assertActionHalted('delete')
            ->assertNotified(
                Notification::make()
                    ->danger()
                    ->title('Неможливо видалити локацію')
                    ->body(
                        'Запасів варіантів товарів на цій локації: 0. Одиниць парку: 1.'
                        .' Подій одиниць парку: 0. Записів зайнятості: 0. Бронювань із видачею тут: 0.'
                        .' Бронювань із поверненням сюди: 0. Подій бронювань на цій локації: 0.'
                    )
            );

        $this->assertDatabaseHas('locations', ['id' => $location->id]);
    }

    public function test_a_location_with_no_holds_is_deleted_from_its_card(): void
    {
        $location = $this->makeLocation();

        Livewire::test(EditLocation::class, ['record' => $location->getRouteKey()])
            ->callAction('delete');

        $this->assertDatabaseMissing('locations', ['id' => $location->id]);
    }

    public function test_the_locations_bulk_delete_action_reports_deleted_and_skipped_counts_with_reasons(): void
    {
        $free = $this->makeLocation();
        $held = $this->makeLocation();
        $this->holdWithFleetUnit($held);

        Livewire::test(ListLocations::class)
            ->callTableBulkAction('delete', [$free, $held])
            ->assertNotified(
                Notification::make()
                    ->title('Видалення локацій')
                    ->body('Видалено: 1. Пропущено: 1. Причина: Одиниць парку — 1.')
            );

        $this->assertDatabaseMissing('locations', ['id' => $free->id]);
        $this->assertDatabaseHas('locations', ['id' => $held->id]);
    }

    /**
     * docs/tasks/P-24-delete-guards.md, "щонайменше один тест справжнім
     * HTTP-запитом на кожну з трьох сутностей".
     */
    public function test_a_real_http_request_opens_the_edit_page_of_a_held_location_without_error(): void
    {
        $user = User::factory()->staff()->create();
        $location = $this->makeLocation();
        $this->holdWithFleetUnit($location);

        $response = $this->actingAs($user)->get(
            EditLocation::getUrl(['record' => $location->getRouteKey()])
        );

        $response->assertOk();
    }
}
