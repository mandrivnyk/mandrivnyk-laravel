<?php

namespace Tests\Feature\Rental;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\RollsBackMigrationFiles;
use Tests\TestCase;

/**
 * P-156: `down()` of the migration that adds `users.board_notes_open`, by file name.
 * No `RefreshDatabase` (DDL commits in MariaDB); the schema is restored in tearDown.
 */
class BoardNotesMigrationRollbackTest extends TestCase
{
    use RollsBackMigrationFiles;

    private const FILE = '2026_10_09_000001_add_board_notes_open_to_users';

    protected function tearDown(): void
    {
        try {
            Artisan::call('migrate');
        } finally {
            parent::tearDown();
        }
    }

    public function test_the_column_goes_and_comes_back_folded(): void
    {
        Artisan::call('migrate');
        DB::table('users')->insert(['name' => 'B', 'email' => 'b-156@example.test', 'password' => 'x', 'board_notes_open' => true]);

        $this->rollBackMigrationFiles([self::FILE]);
        $this->assertFalse(Schema::hasColumn('users', 'board_notes_open'));
        $this->assertSame(1, DB::table('users')->where('email', 'b-156@example.test')->count(), 'the user survives');

        $this->assertSame(0, Artisan::call('migrate'), Artisan::output());
        $this->assertSame(0, (int) DB::table('users')->where('email', 'b-156@example.test')->value('board_notes_open'));

        DB::table('users')->where('email', 'b-156@example.test')->delete();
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
