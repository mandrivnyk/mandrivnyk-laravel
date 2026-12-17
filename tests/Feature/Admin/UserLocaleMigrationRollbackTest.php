<?php

namespace Tests\Feature\Admin;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\RollsBackMigrationFiles;
use Tests\TestCase;

/**
 * P-672: `down()` of the migration that adds `users.locale`, by file name.
 * No `RefreshDatabase` (DDL commits in MariaDB); the schema is restored in tearDown.
 * A plain column with a default: it leans on no other migration, so it is rolled alone.
 */
class UserLocaleMigrationRollbackTest extends TestCase
{
    use RollsBackMigrationFiles;

    private const FILE = '2026_12_18_000001_add_locale_to_users';

    private const EMAIL = 'l-672@example.test';

    protected function tearDown(): void
    {
        try {
            Artisan::call('migrate');
            DB::table('users')->where('email', self::EMAIL)->delete();
        } finally {
            parent::tearDown();
        }
    }

    public function test_the_column_goes_and_comes_back_with_its_default(): void
    {
        Artisan::call('migrate');
        DB::table('users')->insert(['name' => 'L', 'email' => self::EMAIL, 'password' => 'x', 'locale' => 'de']);

        $this->rollBackMigrationFiles([self::FILE]);
        $this->assertFalse(Schema::hasColumn('users', 'locale'));
        $this->assertSame(1, DB::table('users')->where('email', self::EMAIL)->count(), 'the user survives');

        $this->assertSame(0, Artisan::call('migrate'), Artisan::output());

        // The chosen language does NOT survive a rollback, and nothing pretends otherwise: the column
        // comes back holding its default for everyone, which is the state P-97 had.
        $this->assertSame('uk', DB::table('users')->where('email', self::EMAIL)->value('locale'));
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
        $this->assertStringNotContainsString('config(', $code, 'P-99: the default is written here, not fetched');
    }
}
