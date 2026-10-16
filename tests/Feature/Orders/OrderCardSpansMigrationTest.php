<?php

namespace Tests\Feature\Orders;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\RollsBackMigrationFiles;
use Tests\TestCase;

/**
 * P-293: the migration that widens `users.order_card_blocks`, by file name, against the live schema.
 * No `RefreshDatabase` (DDL commits in MariaDB); the schema is restored in tearDown.
 */
class OrderCardSpansMigrationTest extends TestCase
{
    use RollsBackMigrationFiles;

    private const WIDEN = '2026_10_16_000002_widen_order_card_blocks_on_users';

    protected function tearDown(): void
    {
        Artisan::call('migrate');

        parent::tearDown();
    }

    private function lengthOfColumn(): int
    {
        return (int) DB::table('information_schema.columns')
            ->where('table_schema', DB::getDatabaseName())->where('table_name', 'users')->where('column_name', 'order_card_blocks')
            ->value('character_maximum_length');
    }

    private function defaultOfColumn(): ?string
    {
        return DB::table('information_schema.columns')
            ->where('table_schema', DB::getDatabaseName())->where('table_name', 'users')->where('column_name', 'order_card_blocks')
            ->value('column_default');
    }

    public function test_the_column_holds_128_and_keeps_its_default_and_its_values(): void
    {
        Artisan::call('migrate');
        $this->assertSame(128, $this->lengthOfColumn());
        $this->assertSame("'order,client,items,deposit,delivery,events'", $this->defaultOfColumn());

        $long = 'items:2,order:2,client:2,deposit:2,delivery:2,events:2';
        DB::table('users')->insert(['name' => 'S', 'email' => 's-293@example.test', 'password' => 'x', 'order_card_blocks' => $long]);
        $this->assertSame($long, DB::table('users')->where('email', 's-293@example.test')->value('order_card_blocks'));
        DB::table('users')->where('email', 's-293@example.test')->delete();
    }

    public function test_down_narrows_it_back_and_a_value_that_does_not_fit_becomes_the_default_order(): void
    {
        Artisan::call('migrate');
        $fits = 'items:2,order,client,deposit,delivery,events';
        $tooLong = str_repeat('items:2,', 10);
        DB::table('users')->insert([
            ['name' => 'A', 'email' => 'a-293@example.test', 'password' => 'x', 'order_card_blocks' => $fits],
            ['name' => 'B', 'email' => 'b-293@example.test', 'password' => 'x', 'order_card_blocks' => $tooLong],
        ]);

        $this->rollBackMigrationFiles([self::WIDEN]);

        $this->assertSame(64, $this->lengthOfColumn());
        $this->assertSame("'order,client,items,deposit,delivery,events'", $this->defaultOfColumn());
        $this->assertSame($fits, DB::table('users')->where('email', 'a-293@example.test')->value('order_card_blocks'));
        $this->assertSame('order,client,items,deposit,delivery,events', DB::table('users')->where('email', 'b-293@example.test')->value('order_card_blocks'));
        $this->assertSame(0, Artisan::call('migrate'), Artisan::output());
        $this->assertSame(128, $this->lengthOfColumn());

        DB::table('users')->whereIn('email', ['a-293@example.test', 'b-293@example.test'])->delete();
    }

    public function test_the_migration_refers_to_no_class_of_the_application(): void
    {
        $code = '';
        foreach (token_get_all(file_get_contents(database_path('migrations/'.self::WIDEN.'.php'))) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $code .= is_array($token) ? $token[1] : $token;
        }
        $this->assertStringNotContainsString('App\\', $code);
    }
}
