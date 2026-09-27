<?php

namespace Tests\Feature\Rental;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * P-23 (docs/tasks/P-23-delete-product.md), "Готово, коли": `down()` must be
 * proven, and the proof must live in the repository rather than a chat
 * transcript (docs/tasks/README.md, "доказ down() у репозиторії"). This runs
 * `2026_09_26_000002_cascade_rental_tariffs_catalogue_product_id` backwards
 * and forwards against the real test database and asserts the foreign key's
 * `ON DELETE` rule on both sides via `information_schema`, rather than
 * trusting `dropForeign`/`foreign()` are correct by inspection — same shape
 * as `CatalogueStoreProductIdMigrationRollbackTest`.
 *
 * Deliberately does *not* use `RefreshDatabase`: `migrate`/`migrate:rollback`
 * issue DDL, which implicitly commits in MariaDB and would break that
 * trait's wrapping transaction — same reasoning as the sibling rollback
 * tests. The test restores the schema to fully migrated before it returns.
 *
 * `--step` was 1 as of 2026-09-26, when this was the newest migration in
 * the repository. P-27's
 * `2026_09_27_000001_restrict_catalogue_categories_parent_id` landed on top
 * of it, making it 2; `P-31` (docs/tasks/P-31-attribute-schema.md) then
 * landed nine more, making it 11; `P-32`'s (docs/tasks/P-32-category-urls.md)
 * `2026_09_27_000011_add_slug_to_catalogue_categories_table` landed on top of
 * that, so it is now 12 — same drift every sibling rollback test's own
 * docblock describes.
 */
class CascadeRentalTariffsCatalogueProductIdMigrationRollbackTest extends TestCase
{
    protected function tearDown(): void
    {
        // Whatever happens in the test body, leave the database fully
        // migrated for every test that runs after this one.
        Artisan::call('migrate');

        parent::tearDown();
    }

    private function deleteRule(): string
    {
        $row = DB::selectOne(
            'select DELETE_RULE from information_schema.REFERENTIAL_CONSTRAINTS '.
            'where CONSTRAINT_SCHEMA = DATABASE() and TABLE_NAME = ? and CONSTRAINT_NAME = ?',
            ['rental_tariffs', 'rental_tariffs_catalogue_product_id_foreign']
        );

        $this->assertNotNull($row, 'Expected rental_tariffs_catalogue_product_id_foreign to exist');

        return $row->DELETE_RULE;
    }

    public function test_rolling_back_and_remigrating_the_tariff_cascade_migration_reproduces_the_schema(): void
    {
        Artisan::call('migrate');

        $this->assertSame('CASCADE', $this->deleteRule(), 'rental_tariffs.catalogue_product_id must be CASCADE after migrate (P-23)');
        // The FK's supporting index and the table itself must survive —
        // only the ON DELETE rule changes.
        $this->assertTrue(Schema::hasTable('rental_tariffs'), "rental_tariffs itself must not be dropped by this migration's down()");
        $this->assertTrue(Schema::hasColumn('rental_tariffs', 'catalogue_product_id'));

        $exitCode = Artisan::call('migrate:rollback', ['--step' => 16]);
        $this->assertSame(0, $exitCode, Artisan::output());

        $this->assertSame('RESTRICT', $this->deleteRule(), 'rental_tariffs.catalogue_product_id must be RESTRICT after rolling back the P-23 migration');

        $exitCode = Artisan::call('migrate');
        $this->assertSame(0, $exitCode, Artisan::output());

        $this->assertSame('CASCADE', $this->deleteRule(), 'rental_tariffs.catalogue_product_id must be CASCADE again after re-migrating');
    }
}
