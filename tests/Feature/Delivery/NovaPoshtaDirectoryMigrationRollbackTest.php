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

    private const MIGRATIONS = ['2026_10_18_000003_create_nova_poshta_directory'];

    private const TABLES = ['nova_poshta_loads', 'nova_poshta_cities', 'nova_poshta_branches'];

    protected function tearDown(): void
    {
        Artisan::call('migrate');

        parent::tearDown();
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
