<?php

namespace Tests\Feature\Rental;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\RollsBackMigrationFiles;
use Tests\TestCase;

/**
 * P-279: `down()` drops the journal of the catalogue, `up()` brings it back; no history is carried over.
 * The subject has no foreign key on purpose: the line of a deleted product outlives the product.
 */
class CatalogueEventsMigrationRollbackTest extends TestCase
{
    use RollsBackMigrationFiles;

    private const MIGRATION = '2026_10_14_000002_create_catalogue_events_table';

    protected function tearDown(): void
    {
        Artisan::call('migrate');

        parent::tearDown();
    }

    public function test_the_journal_table_goes_and_comes_back_with_its_keys_and_widths(): void
    {
        Artisan::call('migrate');
        $columns = collect(Schema::getColumns('catalogue_events'))->keyBy('name');
        $this->assertSame('varchar(16)', $columns['subject']['type']);
        $this->assertSame('varchar(16)', $columns['type']['type']);
        $this->assertTrue($columns['actor_id']['nullable']);
        $this->assertTrue($columns['field']['nullable']);
        $this->assertFalse($columns['subject_id']['nullable']);
        $keys = collect(Schema::getForeignKeys('catalogue_events'))->pluck('columns')->map(fn ($c) => $c[0])->all();
        $this->assertSame(['actor_id'], $keys, 'only the actor is a key: the subject may be gone');

        $this->rollBackMigrationFiles([self::MIGRATION]);
        $this->assertFalse(Schema::hasTable('catalogue_events'));

        $this->assertSame(0, Artisan::call('migrate'), Artisan::output());
        $this->assertTrue(Schema::hasTable('catalogue_events'));
    }
}
