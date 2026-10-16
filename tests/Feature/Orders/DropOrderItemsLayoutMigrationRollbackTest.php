<?php

namespace Tests\Feature\Orders;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\RollsBackMigrationFiles;
use Tests\TestCase;

/**
 * P-294: the migration that takes `users.order_items_layout` away (the tiles of P-289 were removed). `down()` by file
 * name puts the column back as P-289 made it; `up()` removes it again and touches no neighbour.
 * No `RefreshDatabase` (DDL commits in MariaDB); the schema is restored in tearDown.
 */
class DropOrderItemsLayoutMigrationRollbackTest extends TestCase
{
    use RollsBackMigrationFiles;

    private const DROP = '2026_10_16_000003_drop_order_items_layout_from_users';

    protected function tearDown(): void
    {
        Artisan::call('migrate');

        parent::tearDown();
    }

    public function test_down_puts_the_column_back_as_it_was_and_up_takes_it_away_leaving_the_neighbour(): void
    {
        Artisan::call('migrate');
        $this->assertFalse(Schema::hasColumn('users', 'order_items_layout'), 'after the migration the column is gone');
        DB::table('users')->insert(['name' => 'L', 'email' => 'l-294@example.test', 'password' => 'x', 'order_item_columns' => 'deposit,name']);

        $this->rollBackMigrationFiles([self::DROP]);
        $this->assertTrue(Schema::hasColumn('users', 'order_items_layout'));
        $column = collect(Schema::getColumns('users'))->firstWhere('name', 'order_items_layout');
        $this->assertFalse($column['nullable']);
        $this->assertStringContainsString('varchar(16)', $column['type']);
        $this->assertSame('table', DB::table('users')->where('email', 'l-294@example.test')->value('order_items_layout'), 'a row reads the table');

        $this->assertSame(0, Artisan::call('migrate'), Artisan::output());
        $this->assertFalse(Schema::hasColumn('users', 'order_items_layout'));
        $this->assertSame('deposit,name', DB::table('users')->where('email', 'l-294@example.test')->value('order_item_columns'), 'the order of the columns is untouched');

        DB::table('users')->where('email', 'l-294@example.test')->delete();
    }

    public function test_the_migration_refers_to_no_class_of_the_application_and_the_old_one_still_stands(): void
    {
        $code = '';
        foreach (token_get_all(file_get_contents(database_path('migrations/'.self::DROP.'.php'))) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $code .= is_array($token) ? $token[1] : $token;
        }
        $this->assertStringNotContainsString('App\\', $code);
        $this->assertFileExists(database_path('migrations/2026_10_16_000001_add_order_items_layout_to_users.php'), 'history is a record: the file that added the column is not deleted');
    }
}
