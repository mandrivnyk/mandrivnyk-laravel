<?php

namespace Tests\Feature\Rental;

use App\Modules\Rental\Models\CatalogueProduct;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * P-44 (docs/tasks/P-44-two-axes-schema.md, ADR 0024): the migration
 * `2026_10_01_000002_split_status_into_two_axes_on_catalogue_products_table`
 * proven on the test database in both directions, with real rows.
 *
 * The dangerous part is not the schema but the data: a column default
 * (`is_rentable` = true) is not a migration of the old value, so the test
 * rolls back to the `status` shape, inserts one `enabled` and one `disabled`
 * product, migrates forward and requires the `disabled` one to stay false.
 *
 * `--path`, not `--step`, so it does not drift when newer migrations land.
 * No `RefreshDatabase`: DDL commits implicitly in MariaDB (same reasoning as
 * the other *MigrationRollbackTest files); tearDown restores the schema and
 * removes its own rows.
 */
class TwoAxesMigrationRollbackTest extends TestCase
{
    private const PATH = 'database/migrations/2026_10_01_000002_split_status_into_two_axes_on_catalogue_products_table.php';

    protected function tearDown(): void
    {
        Artisan::call('migrate');
        DB::table('catalogue_products')->where('slug', 'like', 'p44-%')->delete();

        parent::tearDown();
    }

    /** Runs the migration file itself again, so the assertions test it and not whatever the suite left behind. */
    private function migrateTheFileAfresh(): void
    {
        Artisan::call('migrate');
        $this->assertSame(0, Artisan::call('migrate:rollback', ['--path' => self::PATH]), Artisan::output());
        $this->assertSame(0, Artisan::call('migrate'), Artisan::output());
    }

    private function column(string $name): array
    {
        return collect(Schema::getColumns('catalogue_products'))->keyBy('name')[$name];
    }

    public function test_the_schema_has_two_booleans_with_the_documented_defaults_and_no_status(): void
    {
        $this->migrateTheFileAfresh();

        $this->assertFalse(Schema::hasColumn('catalogue_products', 'status'));
        foreach (['is_rentable' => '1', 'is_published' => '0'] as $name => $default) {
            $column = $this->column($name);
            $this->assertFalse($column['nullable'], "$name must be NOT NULL");
            $this->assertSame($default, (string) $column['default'], "$name default");
        }
    }

    public function test_a_new_row_without_a_value_is_rentable_and_unpublished(): void
    {
        $this->migrateTheFileAfresh();

        $product = CatalogueProduct::create(['slug' => 'p44-new', 'max_quantity' => 1, 'servicing_days' => 0]);

        $this->assertTrue($product->fresh()->is_rentable);
        $this->assertFalse($product->fresh()->is_published);
    }

    public function test_migrating_forward_carries_disabled_over_and_the_default_does_not_override_it(): void
    {
        Artisan::call('migrate');
        $exit = Artisan::call('migrate:rollback', ['--path' => self::PATH]);
        $this->assertSame(0, $exit, Artisan::output());
        $this->assertTrue(Schema::hasColumn('catalogue_products', 'status'));
        $this->assertFalse(Schema::hasColumn('catalogue_products', 'is_rentable'));
        $this->assertFalse(Schema::hasColumn('catalogue_products', 'is_published'));

        $base = ['max_quantity' => 1, 'servicing_days' => 0, 'created_at' => now(), 'updated_at' => now()];
        DB::table('catalogue_products')->insert([
            ['slug' => 'p44-enabled', 'status' => 'enabled'] + $base,
            ['slug' => 'p44-disabled', 'status' => 'disabled'] + $base,
        ]);

        $exit = Artisan::call('migrate');
        $this->assertSame(0, $exit, Artisan::output());

        $this->assertFalse(Schema::hasColumn('catalogue_products', 'status'));
        $this->assertEquals(1, DB::table('catalogue_products')->where('slug', 'p44-enabled')->value('is_rentable'));
        $this->assertEquals(0, DB::table('catalogue_products')->where('slug', 'p44-disabled')->value('is_rentable'), 'a disabled row must not become rentable');
        $this->assertEquals(0, DB::table('catalogue_products')->where('slug', 'like', 'p44-%')->where('is_published', '<>', 0)->count());
    }

    public function test_rolling_back_restores_status_from_is_rentable(): void
    {
        Artisan::call('migrate');
        CatalogueProduct::create(['slug' => 'p44-on', 'is_rentable' => true, 'max_quantity' => 1, 'servicing_days' => 0]);
        CatalogueProduct::create(['slug' => 'p44-off', 'is_rentable' => false, 'max_quantity' => 1, 'servicing_days' => 0]);

        $exit = Artisan::call('migrate:rollback', ['--path' => self::PATH]);
        $this->assertSame(0, $exit, Artisan::output());

        $this->assertFalse(Schema::hasColumn('catalogue_products', 'is_rentable'));
        $status = $this->column('status');
        $this->assertFalse($status['nullable']);
        $this->assertStringContainsString('varchar(16)', $status['type']);
        $this->assertSame('enabled', DB::table('catalogue_products')->where('slug', 'p44-on')->value('status'));
        $this->assertSame('disabled', DB::table('catalogue_products')->where('slug', 'p44-off')->value('status'));
        $this->assertSame(0, DB::table('catalogue_products')->where('status', '')->count());

        Artisan::call('migrate');
        $this->assertEquals(0, DB::table('catalogue_products')->where('slug', 'p44-off')->value('is_rentable'));
    }
}
