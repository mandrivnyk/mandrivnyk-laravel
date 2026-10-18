<?php

namespace Tests\Feature\Rental;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\RollsBackMigrationFiles;
use Tests\TestCase;

/**
 * P-194: `down()` of the lost-demand table, by file name. No `RefreshDatabase` (DDL commits in MariaDB).
 * Predecessors, named: `catalogue_products` (2026_09_22 create_catalogue_products) and the users table,
 * which the foreign keys point at; the rollback names only this file and leaves them.
 */
class LostDemandMigrationRollbackTest extends TestCase
{
    use RollsBackMigrationFiles;

    private const FILE = '2026_10_10_000002_create_rental_lost_demand';

    /** P-342: alters the table the file above makes, so it goes first and comes back after (see RollsBackMigrationFiles). */
    private const ALTERED_BY = '2026_10_18_000002_make_lost_demand_actor_nullable';

    protected function tearDown(): void
    {
        try {
            Artisan::call('migrate');
        } finally {
            parent::tearDown();
        }
    }

    public function test_the_table_goes_and_comes_back_empty_and_its_predecessors_stay(): void
    {
        Artisan::call('migrate');
        $this->assertTrue(Schema::hasTable('rental_lost_demand'));

        $this->rollBackMigrationFiles([self::FILE, self::ALTERED_BY]);

        $this->assertFalse(Schema::hasTable('rental_lost_demand'));
        $this->assertTrue(Schema::hasTable('catalogue_products'));
        $this->assertTrue(Schema::hasTable('users'));

        $this->assertSame(0, Artisan::call('migrate'), Artisan::output());
        $this->assertSame(0, DB::table('rental_lost_demand')->count(), 'nothing wrote this before: a fresh table is empty');
    }

    public function test_the_migration_refers_to_no_class_of_the_application(): void
    {
        $code = '';
        foreach (token_get_all(file_get_contents(database_path('migrations/'.self::FILE.'.php'))) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $code .= is_array($token) ? $token[1] : $token;
        }
        $this->assertStringNotContainsString('App\\', $code);
    }
}
