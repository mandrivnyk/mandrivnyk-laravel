<?php

namespace Tests\Feature\Orders;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\RollsBackMigrationFiles;
use Tests\TestCase;

/**
 * P-158: `down()` of the migration that adds `users.order_card_width`, by file name.
 * No `RefreshDatabase` (DDL commits in MariaDB); the schema is restored in tearDown.
 *
 * Predecessors, named: the column sits after `role`, which comes from
 * `2026_10_02_000003_add_role_to_users_table`, on the table of
 * `0001_01_01_000000_create_users_table`. The new `down()` leans on neither, and
 * the second test rolls all three back together to prove it.
 */
class OrderCardWidthMigrationRollbackTest extends TestCase
{
    use RollsBackMigrationFiles;

    /** P-248: `users.role` has a foreign key to `roles`; the column cannot be dropped while it stands. */
    /** P-249: `add_role_to_users_table` reads `is_staff` when it runs again, so the column must be back first. */
    private const DROP_FLAG = '2026_10_12_000003_drop_is_staff_from_users';

    private const ROLES = '2026_10_12_000001_create_roles_and_role_powers';

    private const WIDTH = '2026_10_08_000004_add_order_card_width_to_users';

    protected function tearDown(): void
    {
        Artisan::call('migrate');

        parent::tearDown();
    }

    public function test_the_column_goes_and_comes_back_with_its_default(): void
    {
        Artisan::call('migrate');
        DB::table('users')->insert(['name' => 'W', 'email' => 'w-158@example.test', 'password' => 'x', 'order_card_width' => 'full']);

        $this->rollBackMigrationFiles([self::WIDTH]);
        $this->assertFalse(Schema::hasColumn('users', 'order_card_width'));
        $this->assertSame(1, DB::table('users')->where('email', 'w-158@example.test')->count(), 'the user survives');

        $this->assertSame(0, Artisan::call('migrate'), Artisan::output());
        $this->assertSame('narrow', DB::table('users')->where('email', 'w-158@example.test')->value('order_card_width'));

        DB::table('users')->where('email', 'w-158@example.test')->delete();
    }

    public function test_it_rolls_back_together_with_its_predecessors(): void
    {
        Artisan::call('migrate');
        $this->rollBackMigrationFiles([self::DROP_FLAG, self::ROLES, self::WIDTH, '2026_10_02_000003_add_role_to_users_table']);
        $this->assertFalse(Schema::hasColumn('users', 'role'));
        $this->assertFalse(Schema::hasColumn('users', 'order_card_width'));

        $this->assertSame(0, Artisan::call('migrate'), Artisan::output());
        $this->assertTrue(Schema::hasColumn('users', 'role'));
        $this->assertTrue(Schema::hasColumn('users', 'order_card_width'));
    }

    public function test_the_migration_refers_to_no_class_of_the_application(): void
    {
        $code = '';
        foreach (token_get_all(file_get_contents(database_path('migrations/'.self::WIDTH.'.php'))) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $code .= is_array($token) ? $token[1] : $token;
        }
        $this->assertStringNotContainsString('App\\', $code);
    }
}
