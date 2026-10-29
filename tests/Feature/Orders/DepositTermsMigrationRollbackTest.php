<?php

namespace Tests\Feature\Orders;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\RollsBackMigrationFiles;
use Tests\TestCase;

/**
 * P-149: `down()` of the two deposit migrations on the test database, by file
 * name. No `RefreshDatabase` (DDL commits in MariaDB); the schema is restored
 * in tearDown.
 *
 * Predecessors, named: the rule columns sit on the table made by
 * `2026_10_04_000009_create_rental_shop_settings_table` and reshaped by
 * `2026_10_04_000016_move_shop_setting_name_to_translations`; the order columns
 * sit on `orders` (`2026_10_01_000003_create_orders_table`). Neither new
 * `down()` leans on their state, and the third test rolls the chain back
 * together to prove it, oldest included.
 */
class DepositTermsMigrationRollbackTest extends TestCase
{
    use RollsBackMigrationFiles;

    private const RULE = '2026_10_08_000001_add_deposit_rule_to_rental_shop_settings';

    private const TERMS = '2026_10_08_000002_add_deposit_snapshot_to_orders';

    /** P-152: the base of the deposit stops being a setting; it must go first when the chain is rolled back. */
    private const DROP_BASE = '2026_10_08_000003_drop_deposit_base_from_rental_shop_settings';

    private const RULE_COLUMNS = ['deposit_base', 'deposit_document_percent', 'deposit_documents', 'deposit_forms'];

    private const TERMS_COLUMNS = ['deposit_document_percent', 'deposit_documents', 'deposit_forms', 'deposit_custom_amount', 'deposit_custom_note'];

    /**
     * P-500: the shop settings row is seeded by the schema dump and COMMITTED - there is no transaction in
     * this class (DDL commits), so whatever a test writes into it stays in the worker's database for
     * every test that runs there afterwards. The test below that sets the percent to 35 used to leave it
     * at 35 unless its sibling that re-creates the table happened to run after it in the same worker:
     * true while whole files are dealt out in order, false the moment tests are dealt out one by one.
     * So the value is taken before the test and put back in tearDown, where a failing body cannot skip it.
     */
    private ?int $percentFound = null;

    protected function setUp(): void
    {
        parent::setUp();

        Artisan::call('migrate');
        $this->percentFound = (int) DB::table('rental_shop_settings')->value('deposit_document_percent');
    }

    protected function tearDown(): void
    {
        Artisan::call('migrate');

        if ($this->percentFound !== null) {
            DB::table('rental_shop_settings')->update(['deposit_document_percent' => $this->percentFound]);
        }

        parent::tearDown();
    }

    public function test_the_rule_columns_go_and_come_back_with_the_starting_values(): void
    {
        Artisan::call('migrate');
        $this->rollBackMigrationFiles([self::DROP_BASE, self::RULE]);

        foreach (self::RULE_COLUMNS as $column) {
            $this->assertFalse(Schema::hasColumn('rental_shop_settings', $column), $column);
        }
        $this->assertSame(1, DB::table('rental_shop_settings')->count(), 'the row survives');

        $this->assertSame(0, Artisan::call('migrate'), Artisan::output());
        $row = DB::table('rental_shop_settings')->first();
        $this->assertSame(50, (int) $row->deposit_document_percent);
        $this->assertSame(['Готівка', 'Переказ на рахунок'], json_decode($row->deposit_forms, true));
        $this->assertFalse(Schema::hasColumn('rental_shop_settings', 'deposit_base'), 'P-152: the base does not come back with the chain');
    }

    public function test_dropping_the_base_rolls_back_to_the_used_default_and_leaves_the_other_settings(): void
    {
        Artisan::call('migrate');
        DB::table('rental_shop_settings')->update(['deposit_document_percent' => 35]);
        $this->assertFalse(Schema::hasColumn('rental_shop_settings', 'deposit_base'));

        $this->rollBackMigrationFiles([self::DROP_BASE]);

        $this->assertTrue(Schema::hasColumn('rental_shop_settings', 'deposit_base'));
        $row = DB::table('rental_shop_settings')->first();
        $this->assertSame(['used', 35], [$row->deposit_base, (int) $row->deposit_document_percent]);

        $this->assertSame(0, Artisan::call('migrate'), Artisan::output());
        $this->assertFalse(Schema::hasColumn('rental_shop_settings', 'deposit_base'));
        $this->assertSame(35, (int) DB::table('rental_shop_settings')->value('deposit_document_percent'));
    }

    public function test_the_order_columns_go_and_come_back_empty(): void
    {
        Artisan::call('migrate');
        $this->rollBackMigrationFiles([self::TERMS]);

        foreach (self::TERMS_COLUMNS as $column) {
            $this->assertFalse(Schema::hasColumn('orders', $column), $column);
        }

        $this->assertSame(0, Artisan::call('migrate'), Artisan::output());
        foreach (self::TERMS_COLUMNS as $column) {
            $this->assertTrue(Schema::hasColumn('orders', $column), $column);
        }
    }

    public function test_the_rule_rolls_back_together_with_its_predecessors_and_the_chain_comes_back(): void
    {
        Artisan::call('migrate');
        $this->rollBackMigrationFiles([
            // P-549: the terms of the header are columns of `rental_shop_setting_translations`, which this chain
            // destroys, so they go down FIRST - left standing, the migration stays marked as run and the re-made
            // table comes back without them (the P-184 symptom: the next rollback test in the process falls instead).
            '2026_10_29_000003_add_header_terms_to_rental_shop_setting_translations',
            // P-548: the mark of the header is a column of the same table, so it goes down first, for the same reason.
            '2026_10_29_000001_add_brand_mark_to_rental_shop_settings',
            // P-393: the weekend switch is a column of the same table, so it goes down first, for the same reason.
            '2026_10_20_000003_add_weekend_enabled_to_rental_shop_settings',
            // P-285: a later migration of the same table goes down with it, or it stays marked as run on the re-made table.
            '2026_10_14_000006_add_term_tones_to_rental_shop_settings',
            '2026_10_14_000005_add_list_grid_to_rental_shop_settings',
            '2026_10_14_000004_add_term_display_to_rental_shop_settings',
            self::DROP_BASE,
            self::RULE,
            '2026_10_04_000016_move_shop_setting_name_to_translations',
            '2026_10_04_000009_create_rental_shop_settings_table',
        ]);
        $this->assertFalse(Schema::hasTable('rental_shop_settings'));

        $this->assertSame(0, Artisan::call('migrate'), Artisan::output());
        $this->assertTrue(Schema::hasColumn('rental_shop_settings', 'deposit_document_percent'));
        $this->assertFalse(Schema::hasColumn('rental_shop_settings', 'deposit_base'));
        $this->assertSame(1, DB::table('rental_shop_settings')->count());
    }

    public function test_the_migrations_refer_to_no_class_of_the_application(): void
    {
        foreach ([self::RULE, self::TERMS, self::DROP_BASE] as $name) {
            $code = '';
            foreach (token_get_all(file_get_contents(database_path("migrations/{$name}.php"))) as $token) {
                if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                    continue;
                }
                $code .= is_array($token) ? $token[1] : $token;
            }
            $this->assertStringNotContainsString('App\\', $code, $name);
            $this->assertStringNotContainsString('RentalShopSetting', $code, $name);
        }
    }
}
