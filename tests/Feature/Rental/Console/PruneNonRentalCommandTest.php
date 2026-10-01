<?php

namespace Tests\Feature\Rental\Console;

use App\Modules\Rental\Enums\FleetUnitStatus;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueImage;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\FleetUnit;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\RentalTariff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * P-46: `rental:catalogue:prune-non-rental` deletes imported products that are
 * neither rented nor published — and nothing else.
 */
class PruneNonRentalCommandTest extends TestCase
{
    use RefreshDatabase;

    private function product(?int $legacyId, bool $rentable, bool $published): CatalogueProduct
    {
        static $n = 0;
        $n++;
        $category = CatalogueCategory::create(['sort' => $n, 'is_active' => true]);

        return CatalogueProduct::create([
            'catalogue_category_id' => $category->id,
            'legacy_id' => $legacyId,
            'slug' => "prune-{$n}",
            'is_rentable' => $rentable,
            'is_published' => $published,
            'max_quantity' => 1,
            'servicing_days' => 0,
        ]);
    }

    public function test_it_deletes_only_products_that_are_neither_rented_nor_published_and_is_idempotent(): void
    {
        Storage::fake('public');
        $gone = $this->product(7_100_001, false, false);
        $tariff = RentalTariff::create(['catalogue_product_id' => $gone->id, 'currency' => 'UAH', 'price_next' => 0, 'tier_count' => 14]);
        $image = CatalogueImage::create([
            'catalogue_product_id' => $gone->id, 'path' => "catalogue/{$gone->id}/p.jpg", 'original_filename' => 'p.jpg',
            'ext' => 'jpg', 'width' => 1, 'height' => 1, 'size' => 1, 'sort' => 0,
        ]);
        Storage::disk('public')->put($image->path, 'x');

        $canister = $this->product(7_100_002, false, true);
        $rentedHidden = $this->product(7_100_003, true, false);
        $rented = $this->product(7_100_004, true, true);
        $handMade = $this->product(null, false, false);

        $this->artisan('rental:catalogue:prune-non-rental')
            ->expectsOutputToContain('Deleted: 1 (legacy_id: 7100001)')
            ->assertSuccessful();

        $this->assertDatabaseMissing('catalogue_products', ['id' => $gone->id]);
        $this->assertDatabaseMissing('rental_tariffs', ['id' => $tariff->id]);
        $this->assertDatabaseMissing('catalogue_images', ['id' => $image->id]);
        Storage::disk('public')->assertExists($image->path);
        foreach ([$canister, $rentedHidden, $rented, $handMade] as $kept) {
            $this->assertDatabaseHas('catalogue_products', ['id' => $kept->id]);
        }

        $this->artisan('rental:catalogue:prune-non-rental')
            ->expectsOutputToContain('Nothing to prune')
            ->assertSuccessful();
        $this->assertSame(4, CatalogueProduct::count());
    }

    public function test_it_deletes_nothing_when_no_product_matches_the_rule(): void
    {
        $this->product(7_100_011, false, true);
        $this->product(7_100_012, true, false);
        $this->product(7_100_013, true, true);
        $this->product(null, false, false);

        $this->artisan('rental:catalogue:prune-non-rental')->assertSuccessful();

        $this->assertSame(4, CatalogueProduct::count());
    }

    public function test_dry_run_lists_but_deletes_nothing(): void
    {
        $this->product(7_100_021, false, false);

        $this->artisan('rental:catalogue:prune-non-rental', ['--dry-run' => true])
            ->expectsOutputToContain('Would delete: 1 (legacy_id: 7100021)')
            ->assertSuccessful();

        $this->assertSame(1, CatalogueProduct::count());
    }

    public function test_a_product_held_by_a_fleet_unit_is_reported_and_kept(): void
    {
        $held = $this->product(7_100_031, false, false);
        $location = Location::create([
            'code' => 'kyiv', 'name' => 'Київ', 'role' => LocationRole::Customer,
            'address' => 'Київ, Велика Васильківська 1', 'is_active' => true,
        ]);
        FleetUnit::create([
            'catalogue_product_id' => $held->id, 'inventory_no' => 'INV-P46', 'size' => 'M',
            'current_location_id' => $location->id, 'status' => FleetUnitStatus::Ready,
            'acquired_at' => now()->toDateString(),
        ]);

        $this->artisan('rental:catalogue:prune-non-rental')
            ->expectsOutputToContain('7100031')
            ->assertFailed();

        $this->assertDatabaseHas('catalogue_products', ['id' => $held->id]);
    }
}
