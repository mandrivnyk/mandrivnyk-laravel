<?php

namespace Tests\Feature\Users;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\RollsBackMigrationFiles;
use Tests\TestCase;

/** P-272: `down()` drops the journal, `up()` brings it back; no history is carried over. */
class AccessEventsMigrationRollbackTest extends TestCase
{
    use RollsBackMigrationFiles;

    private const MIGRATION = '2026_10_13_000001_create_access_events_table';

    protected function tearDown(): void
    {
        Artisan::call('migrate');

        parent::tearDown();
    }

    public function test_the_journal_table_goes_and_comes_back_with_its_typed_keys(): void
    {
        Artisan::call('migrate');
        $columns = collect(Schema::getColumns('access_events'))->keyBy('name');
        $this->assertSame('varchar(16)', $columns['type']['type']);
        $this->assertSame('varchar(16)', $columns['role_code']['type']);
        $this->assertTrue($columns['actor_id']['nullable']);
        $this->assertTrue($columns['user_id']['nullable']);
        $this->assertFalse($columns['note']['nullable']);
        $keys = collect(Schema::getForeignKeys('access_events'))->pluck('columns')->map(fn ($c) => $c[0])->sort()->values()->all();
        $this->assertSame(['actor_id', 'user_id'], $keys, 'role_code has no key on purpose: the journal outlives a deleted role');

        $this->rollBackMigrationFiles([self::MIGRATION]);
        $this->assertFalse(Schema::hasTable('access_events'));

        $this->assertSame(0, Artisan::call('migrate'), Artisan::output());
        $this->assertTrue(Schema::hasTable('access_events'));
    }
}
