<?php

namespace Tests\Feature\Rental;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\Concerns\RollsBackMigrationFiles;
use Tests\TestCase;

/**
 * P-110: `down()` by file name through `--path` (`RollsBackMigrationFiles`), not `--step`.
 * No `RefreshDatabase` (DDL commits implicitly in MariaDB): rows made here are removed in tearDown.
 */
class ShortModelNameMigrationRollbackTest extends TestCase
{
    use RollsBackMigrationFiles;

    private const MIGRATIONS = ['2026_10_04_000017_add_short_name_to_catalogue_products'];

    protected function tearDown(): void
    {
        DB::table('catalogue_products')->where('slug', 'like', 'p110-%')->delete();
        Artisan::call('migrate');

        parent::tearDown();
    }

    private function insert(string $slug, array $extra = []): void
    {
        DB::table('catalogue_products')->insert(['slug' => $slug, 'servicing_days' => 1, 'created_at' => now(), 'updated_at' => now()] + $extra);
    }

    public function test_rolling_back_removes_the_column_and_migrating_again_restores_it_empty(): void
    {
        Artisan::call('migrate');
        $this->assertTrue(Schema::hasColumn('catalogue_products', 'short_name'));
        $col = collect(Schema::getColumns('catalogue_products'))->firstWhere('name', 'short_name');
        $this->assertTrue($col['nullable']);
        $this->assertContains($col['default'], [null, 'NULL'], 'no default: empty means not entered');
        $this->insert('p110-a');

        $this->rollBackMigrationFiles(self::MIGRATIONS);
        $this->assertFalse(Schema::hasColumn('catalogue_products', 'short_name'));

        $this->assertSame(0, Artisan::call('migrate'), Artisan::output());
        $this->assertTrue(Schema::hasColumn('catalogue_products', 'short_name'));
        $this->assertSame(0, DB::table('catalogue_products')->whereNotNull('short_name')->count(), 'migrating fills nothing');
    }

    public function test_rollback_refuses_while_a_person_s_name_would_be_lost(): void
    {
        Artisan::call('migrate');
        $this->insert('p110-b', ['short_name' => 'Alfa 2']);

        try {
            $this->rollBackMigrationFiles(self::MIGRATIONS);
            $this->fail('rollback must refuse with an entered name present');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('1 products have a short_name', $e->getMessage());
        }
        $this->assertTrue(Schema::hasColumn('catalogue_products', 'short_name'));
    }
}
