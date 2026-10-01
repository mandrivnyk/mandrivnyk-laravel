<?php

namespace Tests\Feature\Rental;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\RollsBackMigrationFiles;
use Tests\TestCase;

/**
 * E-08 (docs/tasks/E-08-images-from-derivatives.md), "Готово, коли": `down()`
 * must be proven, and the proof must live in the repository rather than a
 * chat transcript (docs/tasks/README.md, "доказ down() у репозиторії"). This
 * runs `2026_09_25_000010_add_source_to_catalogue_images_table` backwards
 * and forwards against the real test database and asserts the schema on
 * both sides, rather than trusting `dropColumn`/`down()` are correct by
 * inspection — same shape as `CatalogueProductPricesMigrationRollbackTest`.
 *
 * Deliberately does *not* use `RefreshDatabase`: `migrate`/`migrate:rollback`
 * issue DDL, which implicitly commits in MariaDB and would break that
 * trait's wrapping transaction — same reasoning as the sibling rollback
 * tests. The test restores the schema to fully migrated before it returns.
 *
 * Rolls back by file name (`RollsBackMigrationFiles`), not `--step`, so it does
 * not drift when newer migrations land (P-49).
 *
 * The other two files are rolled back with it on purpose, not by accident:
 * - `2026_09_27_000013` narrows `catalogue_images.source` to `varchar(16)`, so
 *   re-running only the older migration would leave `source` in a shape the
 *   fully migrated schema never has;
 * - `2026_10_01_000002` (P-44) removed `catalogue_products.status`, which the
 *   same `000013`'s `down()` still alters, so `000013` cannot be rolled back
 *   unless P-44 is rolled back first.
 */
class CatalogueImageSourceMigrationRollbackTest extends TestCase
{
    use RollsBackMigrationFiles;

    private const MIGRATIONS = [
        '2026_09_25_000010_add_source_to_catalogue_images_table',
        '2026_09_27_000013_shrink_short_domain_string_columns',
        '2026_10_01_000002_split_status_into_two_axes_on_catalogue_products_table',
    ];

    protected function tearDown(): void
    {
        // Whatever happens in the test body, leave the database fully
        // migrated for every test that runs after this one.
        Artisan::call('migrate');

        parent::tearDown();
    }

    public function test_rolling_back_and_remigrating_the_source_column_migration_reproduces_the_schema(): void
    {
        Artisan::call('migrate');

        $this->assertTrue(Schema::hasColumn('catalogue_images', 'source'), 'source must exist after migrate (E-08)');

        $columnsBeforeRollback = collect(Schema::getColumns('catalogue_images'))->keyBy('name');
        $this->assertFalse($columnsBeforeRollback['source']['nullable'], 'source must be NOT NULL');
        $this->assertSame("'original'", $columnsBeforeRollback['source']['default'], 'source must default to original');

        $this->rollBackMigrationFiles(self::MIGRATIONS);

        $this->assertFalse(Schema::hasColumn('catalogue_images', 'source'), 'source must be gone after rolling back the E-08 migration');
        // The table itself (P-16) must survive — only the E-08 column goes.
        $this->assertTrue(Schema::hasTable('catalogue_images'), "catalogue_images itself must not be dropped by this migration's down()");

        $exitCode = Artisan::call('migrate');
        $this->assertSame(0, $exitCode, Artisan::output());

        $this->assertTrue(Schema::hasColumn('catalogue_images', 'source'), 'source must come back after re-migrating');
        $columnsAfterRemigrate = collect(Schema::getColumns('catalogue_images'))->keyBy('name');
        $this->assertFalse($columnsAfterRemigrate['source']['nullable'], 'source must be NOT NULL again after re-migrating');
        $this->assertSame("'original'", $columnsAfterRemigrate['source']['default'], 'source must default to original again after re-migrating');
    }
}
