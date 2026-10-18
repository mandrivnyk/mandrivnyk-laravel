<?php

namespace Tests\Feature\Delivery;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\RollsBackMigrationFiles;
use Tests\TestCase;

/**
 * P-343: the directory migration goes backwards and forwards on the test database and `down()` removes exactly
 * what `up()` added. Not `RefreshDatabase`: DDL commits implicitly.
 */
class NovaPoshtaDirectoryMigrationRollbackTest extends TestCase
{
    use RollsBackMigrationFiles;

    // P-353: 000004 adds `name_ru` to these tables, so it goes back with them (the helper's own contract: later migrations tied to the schema).
    private const MIGRATIONS = ['2026_10_18_000003_create_nova_poshta_directory', '2026_10_18_000005_add_second_name_to_nova_poshta_directory', '2026_10_18_000006_add_second_address_to_nova_poshta_branches', '2026_10_18_000007_add_missed_pages_to_nova_poshta_loads'];

    private const TABLES = ['nova_poshta_loads', 'nova_poshta_cities', 'nova_poshta_branches'];

    protected function tearDown(): void
    {
        Artisan::call('migrate');

        parent::tearDown();
    }

    /** P-353: the second-name migration alone - the tables stay, exactly its column and index go, and it comes back. */
    public function test_the_second_name_migration_goes_back_alone_and_takes_only_its_own(): void
    {
        $this->rollBackMigrationFiles(['2026_10_18_000005_add_second_name_to_nova_poshta_directory']);

        foreach (['nova_poshta_cities', 'nova_poshta_branches'] as $table) {
            $this->assertTrue(Schema::hasTable($table), $table);
            $this->assertFalse(Schema::hasColumn($table, 'name_ru'), $table);
            $this->assertTrue(Schema::hasColumn($table, 'name'), $table.': the first name stays');
        }
        $this->assertNotContains('nova_poshta_cities_name_ru_index', collect(Schema::getIndexes('nova_poshta_cities'))->pluck('name')->all());

        $this->assertSame(0, Artisan::call('migrate'), Artisan::output());
        $this->assertTrue(Schema::hasColumn('nova_poshta_branches', 'name_ru'));
        $this->assertContains('nova_poshta_cities_name_ru_index', collect(Schema::getIndexes('nova_poshta_cities'))->pluck('name')->all());
    }

    /** P-366: the second-address migration alone - exactly its column goes and comes back. */
    public function test_the_second_address_migration_goes_back_alone_and_takes_only_its_own(): void
    {
        $this->rollBackMigrationFiles(['2026_10_18_000006_add_second_address_to_nova_poshta_branches']);

        $this->assertFalse(Schema::hasColumn('nova_poshta_branches', 'address_ru'));
        $this->assertTrue(Schema::hasColumn('nova_poshta_branches', 'address'), 'the first address stays');
        $this->assertTrue(Schema::hasColumn('nova_poshta_branches', 'name_ru'), 'the earlier migration is untouched');

        $this->assertSame(0, Artisan::call('migrate'), Artisan::output());
        $this->assertTrue(collect(Schema::getColumns('nova_poshta_branches'))->firstWhere('name', 'address_ru')['nullable']);
    }

    public function test_rolling_back_and_remigrating_reproduces_the_schema(): void
    {
        Artisan::call('migrate');
        $names = fn () => collect(Schema::getTables(DB::connection()->getDatabaseName()))->pluck('name')->all();
        $others = array_values(array_diff($names(), self::TABLES));

        $this->rollBackMigrationFiles(self::MIGRATIONS);

        foreach (self::TABLES as $table) {
            $this->assertFalse(Schema::hasTable($table));
        }
        $after = $names();
        sort($others);
        sort($after);
        $this->assertSame($others, $after, 'down() removes exactly the tables up() added');

        $this->assertSame(0, Artisan::call('migrate'), Artisan::output());
        $unique = fn (string $t) => collect(Schema::getIndexes($t))->filter(fn ($i) => $i['unique'])->pluck('columns')->all();
        $this->assertContains(['ref'], $unique('nova_poshta_cities'));
        $this->assertContains(['ref'], $unique('nova_poshta_branches'));
        $this->assertContains('city_ref', collect(Schema::getForeignKeys('nova_poshta_branches'))->pluck('columns')->flatten()->all());
    }
}
