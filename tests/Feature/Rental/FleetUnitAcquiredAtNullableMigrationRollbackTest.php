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
 * P-107: `down()` of the nullable-acquired_at migration, by file name through
 * `--path` (`RollsBackMigrationFiles`), not `--step`. The list is the one
 * file: no later migration touches `fleet_units.acquired_at`.
 *
 * No `RefreshDatabase` (DDL commits implicitly in MariaDB): the rows made
 * here are deleted in tearDown and the schema is restored.
 */
class FleetUnitAcquiredAtNullableMigrationRollbackTest extends TestCase
{
    use RollsBackMigrationFiles;

    private const MIGRATIONS = [
        '2026_10_04_000015_make_fleet_unit_acquired_at_nullable',
    ];

    protected function tearDown(): void
    {
        DB::table('fleet_units')->whereIn('inventory_no', ['p107a-a', 'p107a-b'])->delete();
        DB::table('catalogue_products')->where('slug', 'p107a-rollback')->delete();
        DB::table('locations')->where('code', 'p107a-loc')->delete();
        Artisan::call('migrate');

        parent::tearDown();
    }

    private function nullable(): bool
    {
        return (bool) collect(Schema::getColumns('fleet_units'))->firstWhere('name', 'acquired_at')['nullable'];
    }

    private function insertUnit(string $inventoryNo, ?string $acquiredAt): void
    {
        $location = Location::firstOrCreate(['code' => 'p107a-loc'], ['name' => 'P107', 'role' => LocationRole::Customer, 'address' => 'P107', 'is_active' => true]);
        $product = CatalogueProduct::firstOrCreate(['slug' => 'p107a-rollback'], ['servicing_days' => 1]);

        DB::table('fleet_units')->insert([
            'catalogue_product_id' => $product->id, 'inventory_no' => $inventoryNo, 'size' => null,
            'current_location_id' => $location->id, 'status' => 'ready', 'acquired_at' => $acquiredAt,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_rolling_back_and_remigrating_restores_not_null_and_back(): void
    {
        Artisan::call('migrate');
        $this->assertTrue($this->nullable(), 'nullable after migrate');

        $this->rollBackMigrationFiles(self::MIGRATIONS);
        $this->assertFalse($this->nullable(), 'NOT NULL again after rollback');
        $this->assertSame('date', collect(Schema::getColumns('fleet_units'))->firstWhere('name', 'acquired_at')['type']);

        $this->assertSame(0, Artisan::call('migrate'), Artisan::output());
        $this->assertTrue($this->nullable(), 'nullable again after re-migrating');
    }

    public function test_rollback_refuses_while_a_unit_without_an_acquired_date_exists_and_changes_nothing(): void
    {
        Artisan::call('migrate');
        $this->insertUnit('p107a-a', null);
        $this->insertUnit('p107a-b', '2024-05-01');

        try {
            $this->rollBackMigrationFiles(self::MIGRATIONS);
            $this->fail('rollback must refuse with null dates present');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('1 fleet_units rows', $e->getMessage());
        }

        $this->assertTrue($this->nullable(), 'schema untouched by the refused rollback');
        $this->assertSame(1, DB::table('fleet_units')->where('inventory_no', 'p107a-a')->whereNull('acquired_at')->count(), 'null not turned into a placeholder date');
        $this->assertSame(2, DB::table('fleet_units')->whereIn('inventory_no', ['p107a-a', 'p107a-b'])->count(), 'no row deleted');
    }

    public function test_rollback_succeeds_once_every_unit_has_a_date(): void
    {
        Artisan::call('migrate');
        $this->insertUnit('p107a-b', '2024-05-01');

        $this->rollBackMigrationFiles(self::MIGRATIONS);

        $this->assertFalse($this->nullable());
        $this->assertSame(1, DB::table('fleet_units')->where('inventory_no', 'p107a-b')->count());
    }
}
