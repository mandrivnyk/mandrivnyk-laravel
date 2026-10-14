<?php

namespace Tests\Feature\Orders;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\RollsBackMigrationFiles;
use Tests\TestCase;

/**
 * P-283: `down()` of the migration that adds `users.order_item_columns`, by file name, and what `up()` leaves.
 * No `RefreshDatabase` (DDL commits in MariaDB); the schema is restored in tearDown.
 */
class OrderItemColumnsMigrationRollbackTest extends TestCase
{
    use RollsBackMigrationFiles;

    private const COLUMNS = '2026_10_14_000003_add_order_item_columns_to_users';

    protected function tearDown(): void
    {
        Artisan::call('migrate');

        parent::tearDown();
    }

    public function test_the_column_goes_and_comes_back_with_the_default_order_and_the_neighbour_stays(): void
    {
        Artisan::call('migrate');
        DB::table('users')->insert(['name' => 'C', 'email' => 'c-283@example.test', 'password' => 'x', 'order_item_columns' => 'deposit,name', 'order_card_blocks' => 'events,order']);

        $this->rollBackMigrationFiles([self::COLUMNS]);
        $this->assertFalse(Schema::hasColumn('users', 'order_item_columns'));
        $this->assertTrue(Schema::hasColumn('users', 'order_card_blocks'), 'the order of the blocks is untouched');
        $this->assertSame('events,order', DB::table('users')->where('email', 'c-283@example.test')->value('order_card_blocks'));

        $this->assertSame(0, Artisan::call('migrate'), Artisan::output());
        $this->assertSame('name,quantity,price,sum,term,weekend,prepay,deposit', DB::table('users')->where('email', 'c-283@example.test')->value('order_item_columns'));

        DB::table('users')->where('email', 'c-283@example.test')->delete();
    }

    public function test_the_migration_refers_to_no_class_of_the_application(): void
    {
        $code = '';
        foreach (token_get_all(file_get_contents(database_path('migrations/'.self::COLUMNS.'.php'))) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $code .= is_array($token) ? $token[1] : $token;
        }
        $this->assertStringNotContainsString('App\\', $code);
    }
}
