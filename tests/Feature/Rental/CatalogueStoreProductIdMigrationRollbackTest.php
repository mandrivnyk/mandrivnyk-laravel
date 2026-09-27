<?php

namespace Tests\Feature\Rental;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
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
 * `--step` was 1 as of 2026-09-26, when this was the newest migration in the
 * repository. P-23's
 * `2026_09_26_000002_cascade_rental_tariffs_catalogue_product_id` landed on
 * top of it, making it 2; P-27's
 * `2026_09_27_000001_restrict_catalogue_categories_parent_id` landed on top
 * of that, making it 3; `P-31` (docs/tasks/P-31-attribute-schema.md) then
 * landed nine more, making it 12; `P-32`'s
 * (docs/tasks/P-32-category-urls.md)
 * `2026_09_27_000011_add_slug_to_catalogue_categories_table` landed on top of
 * that, so it is now 13 — same drift every sibling rollback test's own
 * docblock describes. Rolling those migrations back along with this one is
 * harmless here: the assertions below only check
 * `catalogue_products.store_product_id`; the tariff FK's, the category
 * parent FK's, P-31's and P-32's own round trips are proven separately, in
 * `CascadeRentalTariffsCatalogueProductIdMigrationRollbackTest`,
 * `RestrictCatalogueCategoriesParentIdMigrationRollbackTest` and the P-31/
 * P-32 schema/rollback tests.
 */
class CatalogueStoreProductIdMigrationRollbackTest extends TestCase
{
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

        $exitCode = Artisan::call('migrate:rollback', ['--step' => 16]);
        $this->assertSame(0, $exitCode, Artisan::output());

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
