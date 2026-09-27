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
 * `--step` counts back from the newest migration regardless of batch, so it
 * is tied to *this* migration's distance from HEAD, not to some fixed "1"
 * — the exact drift `CatalogueVariantMigrationRollbackTest`'s own docblock
 * describes (P-14 -> E-06 -> P-15). It was 1 when this migration was
 * newest; P-16 (docs/tasks/P-16-product-images.md) landed two more
 * migrations on top
 * (`2026_09_25_000008_create_catalogue_images_table`,
 * `2026_09_25_000009_create_catalogue_variant_image_table`), making it 3;
 * E-08 (docs/tasks/E-08-images-from-derivatives.md) landed one more
 * (`2026_09_25_000010_add_source_to_catalogue_images_table`), so it is now
 * 4. Rolling back those three along with this one is harmless here: the
 * assertions below only look at `catalogue_products`' own columns, and the
 * closing `migrate` brings everything, P-16's and E-08's changes included,
 * back.
 *
 * P-17 (docs/tasks/P-17-drop-store-product-id.md) landed one more
 * (`2026_09_26_000001_drop_store_product_id_from_catalogue_products`), so it
 * was 5.
 *
 * P-23 (docs/tasks/P-23-delete-product.md) landed one more
 * (`2026_09_26_000002_cascade_rental_tariffs_catalogue_product_id`), making
 * it 6.
 *
 * P-27 (docs/tasks/P-27-category-children.md) landed one more
 * (`2026_09_27_000001_restrict_catalogue_categories_parent_id`), making it
 * 7.
 *
 * `P-31` (docs/tasks/P-31-attribute-schema.md) landed nine more
 * (`2026_09_27_000002`–`000010`, including one that adds
 * `catalogue_products.catalogue_product_type_id`), making it 16 — same
 * reasoning, nine migrations further out. Rolling that column back along
 * with this one is harmless here too: the assertions below only look at
 * `price`/`used_price`/`article`.
 *
 * `P-32` (docs/tasks/P-32-category-urls.md) landed one more
 * (`2026_09_27_000011_add_slug_to_catalogue_categories_table`), so it is now
 * 17 — same reasoning. That migration only touches `catalogue_categories`, a
 * table this test does not look at, and its own `down()` is proven
 * separately.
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

        $exitCode = Artisan::call('migrate:rollback', ['--step' => 20]);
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
