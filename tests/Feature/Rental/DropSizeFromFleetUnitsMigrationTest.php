<?php

namespace Tests\Feature\Rental;

use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\Location;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\RollsBackMigrationFiles;
use Tests\TestCase;

/**
 * P-544: the migration that drops `fleet_units.size` proves the column is empty itself, and refuses when it
 * is not (the variant of such a unit is named by a person first, never guessed). Not `RefreshDatabase`: DDL
 * commits implicitly.
 */
class DropSizeFromFleetUnitsMigrationTest extends TestCase
{
    use RollsBackMigrationFiles;

    private const DROP = '2026_10_28_000005_drop_size_from_fleet_units';

    private const PATH = 'database/migrations/'.self::DROP.'.php';

    protected function tearDown(): void
    {
        DB::table('fleet_units')->where('inventory_no', 'like', 'p544-%')->delete();
        DB::table('catalogue_products')->where('slug', 'p544')->delete();
        DB::table('locations')->where('code', 'p544-loc')->delete();
        Artisan::call('migrate');

        parent::tearDown();
    }

    private function insertUnit(string $no, ?string $size): void
    {
        $location = Location::firstOrCreate(['code' => 'p544-loc'], ['name' => 'P544', 'role' => LocationRole::Customer, 'address' => 'P544', 'is_active' => true]);
        $product = CatalogueProduct::firstOrCreate(['slug' => 'p544'], ['servicing_days' => 1]);

        DB::table('fleet_units')->insert([
            'catalogue_product_id' => $product->id, 'inventory_no' => $no, 'size' => $size,
            'current_location_id' => $location->id, 'status' => 'ready', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_it_refuses_while_a_unit_holds_a_size_and_drops_the_column_once_none_does(): void
    {
        $this->rollBackMigrationFiles([self::DROP]);
        $this->assertTrue(Schema::hasColumn('fleet_units', 'size'), 'down() brings the column back');
        $column = collect(Schema::getColumns('fleet_units'))->firstWhere('name', 'size');
        $this->assertTrue($column['nullable'], 'nullable, as P-101 left it');
        $this->assertSame('varchar(255)', $column['type']);

        // null and empty are not a size; a text "0" is, and is not read as zero.
        $this->insertUnit('p544-null', null);
        $this->insertUnit('p544-empty', '');
        $this->insertUnit('p544-zero', '0');
        try {
            Artisan::call('migrate', ['--path' => self::PATH]);
            $this->fail('the migration must refuse a filled column');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('filled in 1 row', $e->getMessage());
        }
        $this->assertTrue(Schema::hasColumn('fleet_units', 'size'), 'nothing was dropped');
        $this->assertSame(3, DB::table('fleet_units')->where('inventory_no', 'like', 'p544-%')->count(), 'and no unit was touched');
        $this->assertSame('0', DB::table('fleet_units')->where('inventory_no', 'p544-zero')->value('size'), 'the value is left as it was');

        DB::table('fleet_units')->where('size', '0')->update(['size' => null]);
        $this->assertSame(0, Artisan::call('migrate', ['--path' => self::PATH]));
        $this->assertFalse(Schema::hasColumn('fleet_units', 'size'));
        $this->assertSame(3, DB::table('fleet_units')->where('inventory_no', 'like', 'p544-%')->count(), 'dropping the column leaves every unit');
    }

    public function test_both_directions_are_safe_to_repeat(): void
    {
        $this->assertSame(0, Artisan::call('migrate'));
        $migration = require base_path(self::PATH);

        $migration->up();
        $this->assertFalse(Schema::hasColumn('fleet_units', 'size'), 'up() on a table without the column is a no-op');

        $migration->down();
        $migration->down();
        $this->assertTrue(Schema::hasColumn('fleet_units', 'size'), 'down() twice leaves one column');
        $migration->up();
        $this->assertFalse(Schema::hasColumn('fleet_units', 'size'));
    }
}
