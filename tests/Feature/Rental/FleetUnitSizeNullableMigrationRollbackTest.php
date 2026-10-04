<?php

namespace Tests\Feature\Rental;

use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\Location;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\Concerns\RollsBackMigrationFiles;
use Tests\TestCase;

/**
 * P-101: `down()` of the nullable-size migration, by file name through
 * `--path` (`RollsBackMigrationFiles`), not `--step`. The list is the one
 * file: no later migration touches `fleet_units.size`.
 *
 * No `RefreshDatabase` (DDL commits implicitly in MariaDB): the rows made
 * here are deleted in tearDown and the schema is restored.
 */
class FleetUnitSizeNullableMigrationRollbackTest extends TestCase
{
    use RollsBackMigrationFiles;

    private const MIGRATIONS = [
        '2026_10_04_000012_make_fleet_unit_size_nullable',
    ];

    protected function tearDown(): void
    {
        DB::table('fleet_units')->whereIn('inventory_no', ['p101-a', 'p101-b'])->delete();
        DB::table('catalogue_products')->where('slug', 'p101-rollback')->delete();
        DB::table('locations')->where('code', 'p101-loc')->delete();
        Artisan::call('migrate');

        parent::tearDown();
    }

    private function nullable(): bool
    {
        return (bool) collect(Schema::getColumns('fleet_units'))->firstWhere('name', 'size')['nullable'];
    }

    private function insertUnit(string $inventoryNo, ?string $size): void
    {
        $location = Location::firstOrCreate(['code' => 'p101-loc'], ['name' => 'P101', 'role' => LocationRole::Customer, 'address' => 'P101', 'is_active' => true]);
        $product = CatalogueProduct::firstOrCreate(['slug' => 'p101-rollback'], ['max_quantity' => 5, 'servicing_days' => 1]);

        DB::table('fleet_units')->insert([
            'catalogue_product_id' => $product->id, 'inventory_no' => $inventoryNo, 'size' => $size,
            'current_location_id' => $location->id, 'status' => 'ready', 'acquired_at' => '2024-05-01',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_rolling_back_and_remigrating_restores_not_null_and_back(): void
    {
        Artisan::call('migrate');
        $this->assertTrue($this->nullable(), 'nullable after migrate');

        $this->rollBackMigrationFiles(self::MIGRATIONS);
        $this->assertFalse($this->nullable(), 'NOT NULL again after rollback');
        $this->assertSame('varchar(255)', collect(Schema::getColumns('fleet_units'))->firstWhere('name', 'size')['type']);

        $this->assertSame(0, Artisan::call('migrate'), Artisan::output());
        $this->assertTrue($this->nullable(), 'nullable again after re-migrating');
    }

    public function test_rollback_refuses_while_a_unit_without_a_size_exists_and_changes_nothing(): void
    {
        Artisan::call('migrate');
        $this->insertUnit('p101-a', null);
        $this->insertUnit('p101-b', 'L');

        try {
            $this->rollBackMigrationFiles(self::MIGRATIONS);
            $this->fail('rollback must refuse with null sizes present');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('1 fleet_units rows', $e->getMessage());
        }

        $this->assertTrue($this->nullable(), 'schema untouched by the refused rollback');
        $this->assertSame(1, DB::table('fleet_units')->where('inventory_no', 'p101-a')->whereNull('size')->count(), 'null not turned into a placeholder');
        $this->assertSame(2, DB::table('fleet_units')->whereIn('inventory_no', ['p101-a', 'p101-b'])->count(), 'no row deleted');
    }

    public function test_rollback_succeeds_once_every_unit_has_a_size(): void
    {
        Artisan::call('migrate');
        $this->insertUnit('p101-b', 'L');

        $this->rollBackMigrationFiles(self::MIGRATIONS);

        $this->assertFalse($this->nullable());
        $this->assertSame(1, DB::table('fleet_units')->where('inventory_no', 'p101-b')->count());
    }
}
