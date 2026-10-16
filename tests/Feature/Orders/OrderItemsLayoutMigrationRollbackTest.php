<?php

namespace Tests\Feature\Orders;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\RollsBackMigrationFiles;
use Tests\TestCase;

/**
 * P-289: `down()` of the migration that adds `users.order_items_layout`, by file name, and what `up()` leaves.
 * No `RefreshDatabase` (DDL commits in MariaDB); the schema is restored in tearDown.
 */
class OrderItemsLayoutMigrationRollbackTest extends TestCase
{
    use RollsBackMigrationFiles;

    private const LAYOUT = '2026_10_16_000001_add_order_items_layout_to_users';

    protected function tearDown(): void
    {
        Artisan::call('migrate');

        parent::tearDown();
    }

    public function test_the_column_goes_and_comes_back_as_a_table_and_the_neighbour_stays(): void
    {
        Artisan::call('migrate');
        DB::table('users')->insert(['name' => 'L', 'email' => 'l-289@example.test', 'password' => 'x', 'order_items_layout' => 'tiles', 'order_item_columns' => 'deposit,name']);

        $this->rollBackMigrationFiles([self::LAYOUT]);
        $this->assertFalse(Schema::hasColumn('users', 'order_items_layout'));
        $this->assertTrue(Schema::hasColumn('users', 'order_item_columns'), 'the order of the columns is untouched');
        $this->assertSame('deposit,name', DB::table('users')->where('email', 'l-289@example.test')->value('order_item_columns'));

        $this->assertSame(0, Artisan::call('migrate'), Artisan::output());
        $this->assertSame('table', DB::table('users')->where('email', 'l-289@example.test')->value('order_items_layout'), 'a row that had no choice reads the table');

        $column = collect(Schema::getColumns('users'))->firstWhere('name', 'order_items_layout');
        $this->assertFalse($column['nullable']);
        $this->assertStringContainsString('varchar(16)', $column['type']);

        DB::table('users')->where('email', 'l-289@example.test')->delete();
    }

    public function test_the_migration_refers_to_no_class_of_the_application(): void
    {
        $code = '';
        foreach (token_get_all(file_get_contents(database_path('migrations/'.self::LAYOUT.'.php'))) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $code .= is_array($token) ? $token[1] : $token;
        }
        $this->assertStringNotContainsString('App\\', $code);
    }
}
