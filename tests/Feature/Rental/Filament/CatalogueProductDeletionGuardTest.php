<?php

namespace Tests\Feature\Rental\Filament;

use App\Models\User;
use App\Modules\Rental\Enums\FleetUnitStatus;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Filament\Resources\CatalogueProducts\Pages\EditCatalogueProduct;
use App\Modules\Rental\Filament\Resources\CatalogueProducts\Pages\ListCatalogueProducts;
use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\FleetUnit;
use App\Modules\Rental\Models\Location;
use Filament\Notifications\Notification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * docs/tasks/P-24-delete-guards.md, "Товар": deleting a product held by a
 * fleet unit, a booking or an occupancy record must say so with a number,
 * not fail with a 500 (docs/tasks/P-23-delete-product.md's original bug
 * report). `App\Modules\Rental\CatalogueProductDeletionTest` already covers
 * the database side (what cascades, what the RESTRICT constraint refuses);
 * this suite is the Filament interface P-23 explicitly left for this card.
 */
class CatalogueProductDeletionGuardTest extends TestCase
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

    private function makeProduct(array $overrides = []): CatalogueProduct
    {
        static $n = 0;
        $n++;

        $category = CatalogueCategory::create(['sort' => $n, 'is_active' => true]);

        return CatalogueProduct::create(array_merge([
            'catalogue_category_id' => $category->id,
            'slug' => "product-{$n}",
            'is_rentable' => true,
            'servicing_days' => 1, 'tracks_units' => true,
        ], $overrides));
    }

    private function makeLocation(): Location
    {
        static $n = 0;
        $n++;

        return Location::create([
            'code' => "loc-{$n}",
            'name' => "Location {$n}",
            'role' => LocationRole::Customer,
            'address' => 'Київ, Велика Васильківська 1',
            'is_active' => true,
        ]);
    }

    private function holdWithFleetUnit(CatalogueProduct $product): void
    {
        FleetUnit::create([
            'catalogue_product_id' => $product->id,
            'inventory_no' => 'INV-'.$product->id,
            'current_location_id' => $this->makeLocation()->id,
            'status' => FleetUnitStatus::Ready,
            'acquired_at' => now()->toDateString(),
        ]);
    }

    public function test_a_product_held_by_a_fleet_unit_is_not_deleted_and_the_card_names_the_reason(): void
    {
        $product = $this->makeProduct();
        $this->holdWithFleetUnit($product);

        Livewire::test(EditCatalogueProduct::class, ['record' => $product->getRouteKey()])
            ->callAction('delete')
            ->assertActionHalted('delete')
            ->assertNotified(
                Notification::make()
                    ->danger()
                    ->title('Неможливо видалити товар')
                    ->body('Одиниць парку: 1. Бронювань: 0. Записів зайнятості: 0.')
            );

        $this->assertDatabaseHas('catalogue_products', ['id' => $product->id]);
    }

    public function test_a_product_with_no_holds_is_deleted_from_its_card(): void
    {
        $product = $this->makeProduct();

        Livewire::test(EditCatalogueProduct::class, ['record' => $product->getRouteKey()])
            ->callAction('delete');

        $this->assertDatabaseMissing('catalogue_products', ['id' => $product->id]);
    }

    public function test_the_products_bulk_delete_action_reports_deleted_and_skipped_counts_with_reasons(): void
    {
        $free = $this->makeProduct();
        $held = $this->makeProduct();
        $this->holdWithFleetUnit($held);

        Livewire::test(ListCatalogueProducts::class)
            ->callTableBulkAction('delete', [$free, $held])
            ->assertNotified(
                Notification::make()
                    ->title('Видалення товарів')
                    ->body('Видалено: 1. Пропущено: 1. Причина: Одиниць парку — 1.')
            );

        $this->assertDatabaseMissing('catalogue_products', ['id' => $free->id]);
        $this->assertDatabaseHas('catalogue_products', ['id' => $held->id]);
    }

    /**
     * docs/tasks/P-24-delete-guards.md, "щонайменше один тест справжнім
     * HTTP-запитом на кожну з трьох сутностей" — same reasoning as
     * `CatalogueProductVariantsBlockTest` (ADR 0018): `Livewire::test()`
     * mounts the component directly and bypasses the panel's own
     * authentication/authorization middleware.
     */
    public function test_a_real_http_request_opens_the_edit_page_of_a_held_product_without_error(): void
    {
        $user = User::factory()->staff()->create();
        $product = $this->makeProduct();
        $this->holdWithFleetUnit($product);

        $response = $this->actingAs($user)->get(
            EditCatalogueProduct::getUrl(['record' => $product->getRouteKey()])
        );

        $response->assertOk();
    }
}
