<?php

namespace Tests\Feature\Rental;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\RollsBackMigrationFiles;
use Tests\TestCase;

/**
 * P-93: `down()` of the settings table proven on the test database, migrate ->
 * rollback -> migrate, by file name and not by step. No `RefreshDatabase`: DDL
 * commits implicitly in MariaDB. Restores the schema in tearDown.
 */
class ShopSettingsMigrationRollbackTest extends TestCase
{
    use RollsBackMigrationFiles;

    /** The translations table has a foreign key to the settings table, so both are named. */
    private const MIGRATIONS = [
        '2026_10_04_000009_create_rental_shop_settings_table',
        '2026_10_04_000016_move_shop_setting_name_to_translations',
        // P-184: these two change the table after it is created, so they go down with it
        // (left out, they stayed marked as run and the re-created table lacked their columns).
        '2026_10_08_000001_add_deposit_rule_to_rental_shop_settings',
        '2026_10_08_000003_drop_deposit_base_from_rental_shop_settings',
        // P-285: the same reason, the columns of the term spelling.
        '2026_10_14_000004_add_term_display_to_rental_shop_settings',
        // P-286: the same reason, the column of the list grid.
        '2026_10_14_000005_add_list_grid_to_rental_shop_settings',
        // P-287: the same reason, the tick and the choice of the term.
        '2026_10_14_000006_add_term_tones_to_rental_shop_settings',
        // P-393: the same reason, the column of the weekend switch.
        '2026_10_20_000003_add_weekend_enabled_to_rental_shop_settings',
        // P-548: the same reason, the column of the header's mark.
        '2026_10_29_000001_add_brand_mark_to_rental_shop_settings',
        // P-549: the same reason, the terms of the header live in the translations table the table above drops.
        '2026_10_29_000003_add_header_terms_to_rental_shop_setting_translations',
    ];

    protected function tearDown(): void
    {
        Artisan::call('migrate');

        parent::tearDown();
    }

    public function test_rolling_back_and_remigrating_reproduces_the_table_and_the_starting_row(): void
    {
        Artisan::call('migrate');
        $this->assertTrue(Schema::hasTable('rental_shop_settings'));

        $this->rollBackMigrationFiles(self::MIGRATIONS);
        $this->assertFalse(Schema::hasTable('rental_shop_settings'));
        $this->assertTrue(Schema::hasTable('rental_settings'), 'the price rules table is not touched');

        $this->assertSame(0, Artisan::call('migrate'), Artisan::output());
        $this->assertTrue(Schema::hasTable('rental_shop_settings'));
        $this->assertSame(1, DB::table('rental_shop_settings')->count());
        $this->assertSame('#100{$order.id}', DB::table('rental_shop_settings')->value('order_number_format'));
    }

    public function test_the_name_round_trips_through_the_translations_and_ukrainian_is_not_invented(): void
    {
        Artisan::call('migrate');
        // P-549: the Ukrainian row exists already (it holds the Ukrainian terms of the header), so the name is typed INTO it.
        DB::table('rental_shop_setting_translations')->where('locale', 'uk')->update(['name' => 'Українська назва']);

        $this->rollBackMigrationFiles(['2026_10_04_000016_move_shop_setting_name_to_translations', '2026_10_29_000003_add_header_terms_to_rental_shop_setting_translations']);
        $this->assertFalse(Schema::hasTable('rental_shop_setting_translations'));
        $this->assertSame('Туристический прокат Mandrivnyk', DB::table('rental_shop_settings')->value('name'), 'the single name comes back from ru');

        $this->assertSame(0, Artisan::call('migrate'), Artisan::output());
        $names = DB::table('rental_shop_setting_translations')->pluck('name', 'locale')->all();
        // P-549: the migration that gives the Ukrainian terms a row gives it NO name - the uk row exists, its name is still not made up.
        $this->assertSame(['ru' => 'Туристический прокат Mandrivnyk', 'uk' => null], $names, 'the old name lands in ru; the uk name is not made up');
        $this->assertFalse(Schema::hasColumn('rental_shop_settings', 'name'));
    }

    public function test_the_migration_refers_to_no_class_of_the_application(): void
    {
        $code = '';
        foreach (token_get_all(file_get_contents(database_path('migrations/'.self::MIGRATIONS[1].'.php'))) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $code .= is_array($token) ? $token[1] : $token;
        }

        $this->assertStringNotContainsString('App\\', $code);
        $this->assertStringNotContainsString('config(', $code);
        $this->assertStringNotContainsString('RentalShopSetting', $code);
    }
}
