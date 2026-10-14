<?php

namespace Tests\Feature\Customers;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\RollsBackMigrationFiles;
use Tests\TestCase;

/** P-278: `down()` drops the journal of a client, `up()` brings it back; no history is carried over. */
class ClientEventsMigrationRollbackTest extends TestCase
{
    use RollsBackMigrationFiles;

    private const MIGRATION = '2026_10_14_000001_create_client_events_table';

    protected function tearDown(): void
    {
        Artisan::call('migrate');

        parent::tearDown();
    }

    public function test_the_journal_table_goes_and_comes_back_with_its_keys_and_widths(): void
    {
        Artisan::call('migrate');
        $columns = collect(Schema::getColumns('client_events'))->keyBy('name');
        $this->assertSame('varchar(16)', $columns['field']['type']);
        $this->assertTrue($columns['actor_id']['nullable']);
        $this->assertTrue($columns['order_id']['nullable']);
        $this->assertTrue($columns['old_value']['nullable']);
        $this->assertFalse($columns['client_id']['nullable']);
        $keys = collect(Schema::getForeignKeys('client_events'))->pluck('columns')->map(fn ($c) => $c[0])->sort()->values()->all();
        $this->assertSame(['actor_id', 'client_id', 'order_id'], $keys);

        $this->rollBackMigrationFiles([self::MIGRATION]);
        $this->assertFalse(Schema::hasTable('client_events'));

        $this->assertSame(0, Artisan::call('migrate'), Artisan::output());
        $this->assertTrue(Schema::hasTable('client_events'));
    }
}
