<?php

namespace Tests\Feature\Rental;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\RollsBackMigrationFiles;
use Tests\TestCase;

/**
 * P-178: `down()` of the board-marks migration proven on the test database, migrate -> rollback ->
 * migrate, naming the file with `--path` (M-15) so it does not drift when newer migrations land.
 * No `RefreshDatabase`: DDL commits implicitly in MariaDB. Restores the schema in tearDown.
 */
class BoardMarksMigrationRollbackTest extends TestCase
{
    use RollsBackMigrationFiles;

    private const MIGRATIONS = [
        '2026_10_09_000002_create_board_marks_table',
    ];

    protected function tearDown(): void
    {
        try {
            Artisan::call('migrate');
        } finally {
            parent::tearDown();
        }
    }

    public function test_rolling_back_and_remigrating_reproduces_the_table_and_its_four_rows(): void
    {
        Artisan::call('migrate');
        $this->assertTrue(Schema::hasTable('board_marks'));

        $this->rollBackMigrationFiles(self::MIGRATIONS);
        $this->assertFalse(Schema::hasTable('board_marks'), 'gone after rollback');
        $this->assertTrue(Schema::hasTable('order_status_labels'), 'rollback must not touch other tables');

        $this->assertSame(0, Artisan::call('migrate'), Artisan::output());
        $this->assertSame(
            ['З', 'С', 'УБ', 'П'],
            DB::table('board_marks')->orderBy('id')->pluck('mark')->all(),
            'the four letters are seeded again'
        );
    }
}
