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
 * `--path` (`RollsBackMigrationFiles`), not `--step`. P-544 drops the column again, so the drop goes down
 * with it (its `down()` puts the column back, which is what the older `down()` needs to find). The two
 * tests that need rows with a size roll the drop back first, insert, and only then roll the older one back:
 * the helper would run `migrate` first, and the drop refuses a filled column.
 *
 * No `RefreshDatabase` (DDL commits implicitly in MariaDB): the rows made
 * here are deleted in tearDown and the schema is restored.
 */
class FleetUnitSizeNullableMigrationRollbackTest extends TestCase
{
    use RollsBackMigrationFiles;

    private const MIGRATIONS = [
        '2026_10_28_000005_drop_size_from_fleet_units',
        '2026_10_04_000012_make_fleet_unit_size_nullable',
    ];

    private const DROP = '2026_10_28_000005_drop_size_from_fleet_units';

    private const NULLABLE = '2026_10_04_000012_make_fleet_unit_size_nullable';

    /** Brings the column back, lets the caller fill it, then rolls only the older migration back. */
    private function rollBackNullableAfter(callable $fill): void
    {
        $this->rollBackMigrationFiles([self::DROP]);
        $fill();
        $this->rollBackNullableAlone();
    }

    /**
     * Rolls back ONLY the nullable migration, leaving the drop rolled back. The helper of
     * {@see RollsBackMigrationFiles} runs `migrate` first, which would re-apply the drop (and refuse, once a
     * row holds a size), so this one bumps the batch and calls `migrate:rollback --path` by hand.
     */
    private function rollBackNullableAlone(): void
    {
        DB::table('migrations')->where('migration', self::NULLABLE)->update(['batch' => (int) DB::table('migrations')->max('batch') + 1]);
        Artisan::call('migrate:rollback', ['--path' => ['database/migrations/'.self::NULLABLE.'.php']]);
    }

    /** The `size` column as the schema has it, or null once P-544 has dropped it. */
    private function sizeColumn(): ?array
    {
        return collect(Schema::getColumns('fleet_units'))->firstWhere('name', 'size');
    }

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
        $column = $this->sizeColumn();
        $this->assertNotNull($column, 'the schema has no `size` column at all here');

        return (bool) $column['nullable'];
    }

    private function insertUnit(string $inventoryNo, ?string $size): void
    {
        $location = Location::firstOrCreate(['code' => 'p101-loc'], ['name' => 'P101', 'role' => LocationRole::Customer, 'address' => 'P101', 'is_active' => true]);
        $product = CatalogueProduct::firstOrCreate(['slug' => 'p101-rollback'], ['servicing_days' => 1]);

        DB::table('fleet_units')->insert([
            'catalogue_product_id' => $product->id, 'inventory_no' => $inventoryNo, 'size' => $size,
            'current_location_id' => $location->id, 'status' => 'ready', 'acquired_at' => '2024-05-01',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /**
     * P-544 changed what a FULL migrate leaves behind: no `size` column at all. So the round trip of P-101 is
     * now read in three steps - the drop back (the column returns nullable, which is P-101's own claim), the
     * nullable one back (NOT NULL varchar(255) again), and forward (gone again).
     */
    public function test_rolling_back_and_remigrating_restores_not_null_and_back(): void
    {
        Artisan::call('migrate');
        $this->assertNull($this->sizeColumn(), 'P-544: a full migrate leaves no `size` at all');

        $this->rollBackMigrationFiles([self::DROP]);
        $this->assertTrue($this->nullable(), 'the drop rolled back puts the column back as P-101 left it: nullable');

        $this->rollBackNullableAlone();
        $this->assertFalse($this->nullable(), 'NOT NULL again after rollback');
        $this->assertSame('varchar(255)', $this->sizeColumn()['type']);

        $this->assertSame(0, Artisan::call('migrate'), Artisan::output());
        $this->assertNull($this->sizeColumn(), 'and the column is gone again after re-migrating');
    }

    public function test_rollback_refuses_while_a_unit_without_a_size_exists_and_changes_nothing(): void
    {
        Artisan::call('migrate');

        try {
            $this->rollBackNullableAfter(function (): void {
                $this->insertUnit('p101-a', null);
                $this->insertUnit('p101-b', 'L');
            });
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

        $this->rollBackNullableAfter(fn () => $this->insertUnit('p101-b', 'L'));

        $this->assertFalse($this->nullable());
        $this->assertSame(1, DB::table('fleet_units')->where('inventory_no', 'p101-b')->count());
    }
}
