<?php

namespace Tests\Feature\Rental;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\RollsBackMigrationFiles;
use Tests\TestCase;

/**
 * P-17 (docs/tasks/P-17-drop-store-product-id.md), "Готово, коли": `down()`
 * must be proven, and the proof must live in the repository rather than a
 * chat transcript (docs/tasks/README.md, "доказ down() у репозиторії"). This
 * runs `2026_09_26_000001_drop_store_product_id_from_catalogue_products`
 * backwards and forwards against the real test database and asserts the
 * schema on both sides, rather than trusting `dropColumn`/`down()` are
 * correct by inspection — same shape as `CatalogueImageSourceMigrationRollbackTest`.
 *
 * Deliberately does *not* use `RefreshDatabase`: `migrate`/`migrate:rollback`
 * issue DDL, which implicitly commits in MariaDB and would break that
 * trait's wrapping transaction — same reasoning as the sibling rollback
 * tests. The test restores the schema to fully migrated before it returns.
 *
 * Rolls back by file name (`RollsBackMigrationFiles`), not `--step`, so it does
 * not drift when newer migrations land (P-49).
 */
class CatalogueStoreProductIdMigrationRollbackTest extends TestCase
{
    use RollsBackMigrationFiles;

    private const MIGRATIONS = [
        '2026_09_26_000001_drop_store_product_id_from_catalogue_products',
    ];

    protected function tearDown(): void
    {
        // Whatever happens in the test body, leave the database fully
        // migrated for every test that runs after this one.
        Artisan::call('migrate');

        parent::tearDown();
    }

    public function test_rolling_back_and_remigrating_the_store_product_id_column_migration_reproduces_the_schema(): void
    {
        Artisan::call('migrate');

        $this->assertFalse(Schema::hasColumn('catalogue_products', 'store_product_id'), 'store_product_id must not exist after migrate (P-17)');

        $this->rollBackMigrationFiles(self::MIGRATIONS);

        $this->assertTrue(Schema::hasColumn('catalogue_products', 'store_product_id'), 'store_product_id must come back after rolling back the P-17 migration');
        // The table itself must survive — only the P-17 column goes.
        $this->assertTrue(Schema::hasTable('catalogue_products'), "catalogue_products itself must not be dropped by this migration's down()");

        $columns = collect(Schema::getColumns('catalogue_products'))->keyBy('name');
        $this->assertTrue($columns['store_product_id']['nullable'], 'store_product_id must come back nullable, same as before P-17');

        $indexed = collect(Schema::getIndexes('catalogue_products'))
            ->contains(fn (array $index) => $index['columns'] === ['store_product_id']);
        $this->assertTrue($indexed, 'store_product_id must come back indexed, same as before P-17');

        $exitCode = Artisan::call('migrate');
        $this->assertSame(0, $exitCode, Artisan::output());

        $this->assertFalse(Schema::hasColumn('catalogue_products', 'store_product_id'), 'store_product_id must be gone again after re-migrating');
    }
}
