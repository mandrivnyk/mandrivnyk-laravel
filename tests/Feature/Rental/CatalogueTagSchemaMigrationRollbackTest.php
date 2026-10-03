<?php

namespace Tests\Feature\Rental;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\RollsBackMigrationFiles;
use Tests\TestCase;

/**
 * P-92: the three tag migrations go backwards and forwards on the test
 * database, listed by file name (`RollsBackMigrationFiles`, P-49) — the
 * pivot first in the list's own order does not matter, the helper rolls back
 * in reverse. Not `RefreshDatabase`: DDL commits implicitly in MariaDB.
 */
class CatalogueTagSchemaMigrationRollbackTest extends TestCase
{
    use RollsBackMigrationFiles;

    private const MIGRATIONS = [
        '2026_10_04_000001_create_catalogue_tags_table',
        '2026_10_04_000002_create_catalogue_tag_translations_table',
        '2026_10_04_000003_create_catalogue_product_tag_table',
    ];

    private const TABLES = ['catalogue_tags', 'catalogue_tag_translations', 'catalogue_product_tag'];

    protected function tearDown(): void
    {
        Artisan::call('migrate');

        parent::tearDown();
    }

    public function test_rolling_back_and_remigrating_the_tag_tables_reproduces_the_schema(): void
    {
        Artisan::call('migrate');
        foreach (self::TABLES as $table) {
            $this->assertTrue(Schema::hasTable($table), "{$table} must exist after migrate");
        }

        $this->rollBackMigrationFiles(self::MIGRATIONS);

        foreach (self::TABLES as $table) {
            $this->assertFalse(Schema::hasTable($table), "{$table} must be gone after rollback");
        }
        $this->assertTrue(Schema::hasTable('catalogue_products'), 'catalogue_products must survive');

        $this->assertSame(0, Artisan::call('migrate'), Artisan::output());

        foreach (self::TABLES as $table) {
            $this->assertTrue(Schema::hasTable($table), "{$table} must exist again");
        }
        $this->assertTrue(
            collect(Schema::getIndexes('catalogue_tags'))->contains(fn (array $i) => $i['unique'] && $i['columns'] === ['legacy_id']),
            'catalogue_tags.legacy_id must be unique'
        );
        $this->assertTrue(
            collect(Schema::getIndexes('catalogue_tag_translations'))->contains(fn (array $i) => $i['unique'] && $i['columns'] === ['catalogue_tag_id', 'locale']),
            'the (tag, locale) unique pair must survive the round trip'
        );
        $this->assertTrue(
            collect(Schema::getIndexes('catalogue_product_tag'))->contains(fn (array $i) => $i['primary'] && $i['columns'] === ['catalogue_product_id', 'catalogue_tag_id']),
            'the pivot keeps its composite primary key'
        );
    }
}
