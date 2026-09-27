<?php

namespace Tests\Feature\Rental;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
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
 * `--step` was 1 as of 2026-09-25, when this was the newest migration in the
 * repository. P-17's
 * `2026_09_26_000001_drop_store_product_id_from_catalogue_products` landed
 * on top of it, making it 2; P-23's
 * `2026_09_26_000002_cascade_rental_tariffs_catalogue_product_id` landed on
 * top of that, making it 3; P-27's
 * `2026_09_27_000001_restrict_catalogue_categories_parent_id` landed on top
 * of that, making it 4; `P-31` (docs/tasks/P-31-attribute-schema.md) then
 * landed nine more, making it 13; `P-32`'s
 * (docs/tasks/P-32-category-urls.md)
 * `2026_09_27_000011_add_slug_to_catalogue_categories_table` landed on top of
 * that, so it is now 14 — same drift every sibling rollback test's own
 * docblock describes. Rolling those migrations back along with this one is
 * harmless here: the assertions below only check `catalogue_images.source`;
 * `store_product_id`'s, the tariff FK's, the category parent FK's, P-31's and
 * P-32's own round trips are proven separately.
 */
class CatalogueImageSourceMigrationRollbackTest extends TestCase
{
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

        $exitCode = Artisan::call('migrate:rollback', ['--step' => 14]);
        $this->assertSame(0, $exitCode, Artisan::output());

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
