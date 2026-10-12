<?php

namespace Tests\Feature\Orders;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\RollsBackMigrationFiles;
use Tests\TestCase;

/**
 * P-241: `down()` of the migration that adds `users.orders_list_width`, by file name.
 * No `RefreshDatabase` (DDL commits in MariaDB); the schema is restored in tearDown.
 * The column is a plain nullable one: it leans on no other migration, so it is rolled alone.
 */
class OrdersListWidthMigrationRollbackTest extends TestCase
{
    use RollsBackMigrationFiles;

    private const FILE = '2026_10_12_000002_add_orders_list_width_to_users';

    protected function tearDown(): void
    {
        try {
            Artisan::call('migrate');
        } finally {
            parent::tearDown();
        }
    }

    public function test_the_column_goes_and_comes_back_as_never_pulled(): void
    {
        Artisan::call('migrate');
        DB::table('users')->insert(['name' => 'L', 'email' => 'l-241@example.test', 'password' => 'x', 'orders_list_width' => 700]);

        $this->rollBackMigrationFiles([self::FILE]);
        $this->assertFalse(Schema::hasColumn('users', 'orders_list_width'));
        $this->assertSame(1, DB::table('users')->where('email', 'l-241@example.test')->count(), 'the user survives');

        $this->assertSame(0, Artisan::call('migrate'), Artisan::output());
        $this->assertNull(DB::table('users')->where('email', 'l-241@example.test')->value('orders_list_width'));

        DB::table('users')->where('email', 'l-241@example.test')->delete();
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
