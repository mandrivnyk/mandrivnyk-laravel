<?php

namespace Tests\Feature\Rental;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * P-15 (docs/tasks/P-15-derived-prices.md), "Готово, коли": `down()` must be
 * proven, and the proof must live in the repository rather than a chat
 * transcript (docs/tasks/README.md, "доказ down() у репозиторії"). This runs
 * `2026_09_25_000007_drop_price_used_price_article_from_catalogue_products`
 * backwards and forwards against the real test database and asserts the
 * schema on both sides, rather than trusting `dropColumn`/`down()` are
 * correct by inspection.
 *
 * Deliberately does *not* use `RefreshDatabase`: `migrate`/`migrate:rollback`
 * issue DDL, which implicitly commits in MariaDB and would break that
 * trait's wrapping transaction — same reasoning as
 * `CatalogueVariantMigrationRollbackTest`. The test restores the schema to
 * fully migrated before it returns, so it leaves the database exactly as
 * every other (`RefreshDatabase`-based) test expects to find it.
 *
 * `--step => 1` rolls back exactly the one migration this test is about,
 * regardless of how many migrations exist before it — unlike a fixed count
 * tied to *this* migration's position, which would need bumping the moment
 * a later migration lands on top (the exact drift
 * `CatalogueVariantMigrationRollbackTest`'s own docblock describes twice
 * already, P-14 -> E-06 -> P-15).
 */
class CatalogueProductPricesMigrationRollbackTest extends TestCase
{
    protected function tearDown(): void
    {
        // Whatever happens in the test body, leave the database fully
        // migrated for every test that runs after this one.
        Artisan::call('migrate');

        parent::tearDown();
    }

    public function test_rolling_back_and_remigrating_the_price_columns_migration_reproduces_the_schema(): void
    {
        Artisan::call('migrate');

        $this->assertFalse(Schema::hasColumn('catalogue_products', 'price'), 'price must not exist after migrate (P-15)');
        $this->assertFalse(Schema::hasColumn('catalogue_products', 'used_price'), 'used_price must not exist after migrate (P-15)');
        $this->assertFalse(Schema::hasColumn('catalogue_products', 'article'), 'article must not exist after migrate (P-15)');

        $exitCode = Artisan::call('migrate:rollback', ['--step' => 1]);
        $this->assertSame(0, $exitCode, Artisan::output());

        $this->assertTrue(Schema::hasColumn('catalogue_products', 'price'), 'price must come back after rolling back the P-15 migration');
        $this->assertTrue(Schema::hasColumn('catalogue_products', 'used_price'), 'used_price must come back after rolling back the P-15 migration');
        $this->assertTrue(Schema::hasColumn('catalogue_products', 'article'), 'article must come back after rolling back the P-15 migration');

        $columns = collect(Schema::getColumns('catalogue_products'))->keyBy('name');
        $this->assertTrue($columns['price']['nullable'], 'price must come back nullable, same as before P-15');
        $this->assertTrue($columns['used_price']['nullable'], 'used_price must come back nullable, same as before P-15');
        $this->assertTrue($columns['article']['nullable'], 'article must come back nullable, same as before P-15');

        $exitCode = Artisan::call('migrate');
        $this->assertSame(0, $exitCode, Artisan::output());

        $this->assertFalse(Schema::hasColumn('catalogue_products', 'price'), 'price must be gone again after re-migrating');
        $this->assertFalse(Schema::hasColumn('catalogue_products', 'used_price'), 'used_price must be gone again after re-migrating');
        $this->assertFalse(Schema::hasColumn('catalogue_products', 'article'), 'article must be gone again after re-migrating');
    }
}
