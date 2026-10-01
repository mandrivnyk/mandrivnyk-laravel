<?php

namespace Tests\Feature\Rental;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * P-42: `down()` of `2026_10_01_000001_create_deposits_table` proven on the
 * test database, migrate -> rollback -> migrate. Uses `--path` rather than
 * `--step`, so it does not drift when newer migrations land. No
 * `RefreshDatabase`: DDL commits implicitly in MariaDB (same reasoning as
 * the other *MigrationRollbackTest files). Restores the schema in tearDown.
 */
class DepositsMigrationRollbackTest extends TestCase
{
    private const PATH = 'database/migrations/2026_10_01_000001_create_deposits_table.php';

    protected function tearDown(): void
    {
        Artisan::call('migrate');

        parent::tearDown();
    }

    public function test_rolling_back_and_remigrating_deposits_reproduces_the_schema(): void
    {
        Artisan::call('migrate');
        $this->assertTrue(Schema::hasTable('deposits'));

        $exitCode = Artisan::call('migrate:rollback', ['--path' => self::PATH]);
        $this->assertSame(0, $exitCode, Artisan::output());
        $this->assertFalse(Schema::hasTable('deposits'), 'deposits must be gone after rollback');
        $this->assertTrue(Schema::hasTable('fleet_units'), 'rollback must not touch other tables');

        $exitCode = Artisan::call('migrate');
        $this->assertSame(0, $exitCode, Artisan::output());
        $this->assertTrue(Schema::hasTable('deposits'), 'deposits must be back after re-migrating');
    }
}
