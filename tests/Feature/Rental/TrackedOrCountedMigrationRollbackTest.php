<?php

namespace Tests\Feature\Rental;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\Concerns\RollsBackMigrationFiles;
use Tests\TestCase;

/**
 * P-107: `down()` of the two migrations, by file name through `--path`
 * (`RollsBackMigrationFiles`), not `--step`. Both are named because the drop of
 * `max_quantity` and the new columns are one card's schema change; they are
 * rolled back newest first by the migrator itself.
 *
 * No `RefreshDatabase` (DDL commits implicitly in MariaDB): rows made here are removed
 * in tearDown and the schema is restored.
 */
class TrackedOrCountedMigrationRollbackTest extends TestCase
{
    use RollsBackMigrationFiles;

    private const MIGRATIONS = [
        '2026_10_04_000013_add_unit_tracking_to_catalogue_products',
        '2026_10_04_000014_drop_max_quantity_from_catalogue_products',
    ];

    protected function tearDown(): void
    {
        DB::table('catalogue_products')->where('slug', 'like', 'p107-%')->delete();
        Artisan::call('migrate');

        parent::tearDown();
    }

    private function insert(string $slug, array $extra = []): void
    {
        DB::table('catalogue_products')->insert(['slug' => $slug, 'servicing_days' => 1, 'created_at' => now(), 'updated_at' => now()] + $extra);
    }

    public function test_rolling_back_restores_max_quantity_and_removes_the_new_columns_and_migrating_again_restores_them(): void
    {
        Artisan::call('migrate');
        $this->assertFalse(Schema::hasColumn('catalogue_products', 'max_quantity'));
        $this->assertTrue(Schema::hasColumn('catalogue_products', 'tracks_units'));
        $this->insert('p107-a');

        $this->rollBackMigrationFiles(self::MIGRATIONS);

        $this->assertTrue(Schema::hasColumn('catalogue_products', 'max_quantity'));
        $this->assertFalse(Schema::hasColumn('catalogue_products', 'tracks_units'));
        $this->assertFalse(Schema::hasColumn('catalogue_products', 'fleet_capacity'));
        $col = collect(Schema::getColumns('catalogue_products'))->firstWhere('name', 'max_quantity');
        $this->assertFalse($col['nullable'], 'NOT NULL as it was');
        $this->assertNull($col['default'], 'no default as it was');
        $this->assertSame(0, (int) DB::table('catalogue_products')->where('slug', 'p107-a')->value('max_quantity'), 'the legacy value was 0 everywhere');

        $this->assertSame(0, Artisan::call('migrate'), Artisan::output());
        $this->assertFalse(Schema::hasColumn('catalogue_products', 'max_quantity'));
        $this->assertTrue(Schema::hasColumn('catalogue_products', 'tracks_units'));
    }

    public function test_every_existing_model_comes_out_of_the_migration_untracked_with_unknown_capacity_not_zero(): void
    {
        Artisan::call('migrate');
        $this->rollBackMigrationFiles(self::MIGRATIONS);
        foreach (range(1, 190) as $i) {
            $this->insert("p107-{$i}", ['max_quantity' => 0]);
        }

        $this->assertSame(0, Artisan::call('migrate'), Artisan::output());

        $rows = DB::table('catalogue_products')->where('slug', 'like', 'p107-%');
        $this->assertSame(190, (clone $rows)->count());
        $this->assertSame(190, (clone $rows)->whereNull('fleet_capacity')->count(), 'unknown, not zero');
        $this->assertSame(0, (clone $rows)->where('fleet_capacity', 0)->count());
        $this->assertSame(190, (clone $rows)->where('tracks_units', 0)->count());
    }

    public function test_dropping_max_quantity_refuses_while_a_row_holds_a_value(): void
    {
        Artisan::call('migrate');
        $this->rollBackMigrationFiles(self::MIGRATIONS);
        $this->insert('p107-b', ['max_quantity' => 3]);

        try {
            Artisan::call('migrate');
            $this->fail('the drop must refuse with a non-zero value present');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('1 products hold a non-zero value', $e->getMessage());
        }
        $this->assertTrue(Schema::hasColumn('catalogue_products', 'max_quantity'));
    }

    public function test_rollback_refuses_while_a_choice_would_be_lost(): void
    {
        Artisan::call('migrate');
        $this->insert('p107-c', ['tracks_units' => 0, 'fleet_capacity' => 4]);

        try {
            $this->rollBackMigrationFiles(self::MIGRATIONS);
            $this->fail('rollback must refuse with an entered capacity present');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('1 models have an entered capacity', $e->getMessage());
        }
        $this->assertTrue(Schema::hasColumn('catalogue_products', 'fleet_capacity'), 'nothing dropped by the refused rollback');
    }
}
