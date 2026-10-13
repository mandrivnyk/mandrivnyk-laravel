<?php

namespace Tests\Feature\Rental;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\RollsBackMigrationFiles;
use Tests\TestCase;

/** P-277: `down()` drops the journal of the settings, `up()` brings it back; no history is carried over. */
class ShopSettingEventsMigrationRollbackTest extends TestCase
{
    use RollsBackMigrationFiles;

    private const MIGRATION = '2026_10_13_000002_create_rental_shop_setting_events_table';

    protected function tearDown(): void
    {
        Artisan::call('migrate');

        parent::tearDown();
    }

    public function test_the_table_goes_and_comes_back_with_a_nullable_actor_and_no_enum(): void
    {
        Artisan::call('migrate');
        $columns = collect(Schema::getColumns('rental_shop_setting_events'))->keyBy('name');
        $this->assertTrue($columns['actor_id']['nullable']);
        $this->assertSame('varchar(32)', $columns['field']['type']);
        $this->assertFalse($columns['note']['nullable']);
        $this->assertFalse($columns['occurred_at']['nullable']);
        $keys = collect(Schema::getForeignKeys('rental_shop_setting_events'))->pluck('columns')->map(fn ($c) => $c[0])->all();
        $this->assertSame(['actor_id'], $keys);

        $this->rollBackMigrationFiles([self::MIGRATION]);
        $this->assertFalse(Schema::hasTable('rental_shop_setting_events'));

        $this->assertSame(0, Artisan::call('migrate'), Artisan::output());
        $this->assertTrue(Schema::hasTable('rental_shop_setting_events'));
    }
}
