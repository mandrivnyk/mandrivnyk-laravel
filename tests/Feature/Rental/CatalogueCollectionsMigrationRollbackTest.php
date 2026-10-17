<?php

namespace Tests\Feature\Rental;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\RollsBackMigrationFiles;
use Tests\TestCase;

/** P-309: the migration goes back and forth and `down()` removes exactly the four tables `up()` added. */
class CatalogueCollectionsMigrationRollbackTest extends TestCase
{
    use RollsBackMigrationFiles;

    private const MIGRATIONS = ['2026_10_17_000002_create_catalogue_collections_tables'];

    private const TABLES = ['catalogue_collections', 'catalogue_collection_translations', 'catalogue_collection_products', 'catalogue_product_relations'];

    protected function tearDown(): void
    {
        Artisan::call('migrate');

        parent::tearDown();
    }

    public function test_rolling_back_and_remigrating_reproduces_the_schema(): void
    {
        Artisan::call('migrate');
        $others = array_values(array_diff(collect(Schema::getTables(DB::connection()->getDatabaseName()))->pluck('name')->all(), self::TABLES));
        foreach (self::TABLES as $t) {
            $this->assertTrue(Schema::hasTable($t));
        }

        $this->rollBackMigrationFiles(self::MIGRATIONS);

        foreach (self::TABLES as $t) {
            $this->assertFalse(Schema::hasTable($t));
        }
        $after = collect(Schema::getTables(DB::connection()->getDatabaseName()))->pluck('name')->all();
        sort($others);
        sort($after);
        $this->assertSame($others, $after, 'down() removes exactly the four tables up() added');

        $this->assertSame(0, Artisan::call('migrate'), Artisan::output());

        $unique = fn (string $t) => collect(Schema::getIndexes($t))->filter(fn ($i) => $i['unique'])->pluck('columns')->all();
        $this->assertContains(['legacy_id'], $unique('catalogue_collections'));
        $this->assertContains(['slug'], $unique('catalogue_collections'));
        $this->assertContains(['catalogue_collection_id', 'catalogue_product_id'], $unique('catalogue_collection_products'));
        $this->assertContains(['catalogue_product_id', 'kind', 'related_product_id'], $unique('catalogue_product_relations'));
    }
}
