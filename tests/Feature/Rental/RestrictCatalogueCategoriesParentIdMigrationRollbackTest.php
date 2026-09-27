<?php

namespace Tests\Feature\Rental;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * P-27 (docs/tasks/P-27-category-children.md), "Готово, коли": `down()` must
 * be proven, and the proof must live in the repository rather than a chat
 * transcript (docs/tasks/README.md, "доказ down() у репозиторії"). This runs
 * `2026_09_27_000001_restrict_catalogue_categories_parent_id` backwards and
 * forwards against the real test database and asserts the foreign key's
 * `ON DELETE` rule on both sides via `information_schema`, rather than
 * trusting `dropForeign`/`foreign()` are correct by inspection — same shape
 * as `CascadeRentalTariffsCatalogueProductIdMigrationRollbackTest`.
 *
 * Deliberately does *not* use `RefreshDatabase`: `migrate`/`migrate:rollback`
 * issue DDL, which implicitly commits in MariaDB and would break that
 * trait's wrapping transaction — same reasoning as the sibling rollback
 * tests. The test restores the schema to fully migrated before it returns.
 *
 * `--step` was 1 as of 2026-09-27, when this was the newest migration in the
 * repository. `P-31` (docs/tasks/P-31-attribute-schema.md) landed nine
 * migrations on top of it, making it 10; `P-32`'s
 * (docs/tasks/P-32-category-urls.md)
 * `2026_09_27_000011_add_slug_to_catalogue_categories_table` landed on top of
 * that, so it is now 11 — same drift every sibling rollback test's own
 * docblock describes. That migration only adds a column to
 * `catalogue_categories`, a table this test does not drop, and its own
 * `down()` is proven separately.
 */
class RestrictCatalogueCategoriesParentIdMigrationRollbackTest extends TestCase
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
            ['catalogue_categories', 'catalogue_categories_parent_id_foreign']
        );

        $this->assertNotNull($row, 'Expected catalogue_categories_parent_id_foreign to exist');

        return $row->DELETE_RULE;
    }

    public function test_rolling_back_and_remigrating_the_category_parent_restrict_migration_reproduces_the_schema(): void
    {
        Artisan::call('migrate');

        $this->assertSame('RESTRICT', $this->deleteRule(), 'catalogue_categories.parent_id must be RESTRICT after migrate (P-27)');
        // The FK's supporting index and the table itself must survive —
        // only the ON DELETE rule changes.
        $this->assertTrue(Schema::hasTable('catalogue_categories'), "catalogue_categories itself must not be dropped by this migration's down()");
        $this->assertTrue(Schema::hasColumn('catalogue_categories', 'parent_id'));

        $exitCode = Artisan::call('migrate:rollback', ['--step' => 11]);
        $this->assertSame(0, $exitCode, Artisan::output());

        $this->assertSame('SET NULL', $this->deleteRule(), 'catalogue_categories.parent_id must be SET NULL after rolling back the P-27 migration');

        $exitCode = Artisan::call('migrate');
        $this->assertSame(0, $exitCode, Artisan::output());

        $this->assertSame('RESTRICT', $this->deleteRule(), 'catalogue_categories.parent_id must be RESTRICT again after re-migrating');
    }
}
