<?php

namespace Tests\Feature\Rental;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * P-14 (docs/tasks/P-14-product-variants.md) "Готово, коли": `down()` must
 * be proven, and the proof must live in the repository rather than a chat
 * transcript. This test runs the P-14 + E-06 migrations backwards and
 * forwards against the real test database and asserts the schema on both
 * sides, rather than trusting that `dropIfExists` is correct by inspection.
 *
 * Extended by E-06 (docs/tasks/E-06-product-variants-etl.md, "Одна правка
 * схеми"): `2026_09_25_000006_add_unique_index_to_suppliers_legacy_id`
 * landed on top of P-14's five migrations, so the round trip covered
 * six, not five — `--step` bumped accordingly. Leaving it at 5 would roll
 * back only the newest five (000006..000002), stranding
 * `2026_09_25_000001_create_suppliers_table` un-rolled-back and making the
 * `suppliers` table wrongly survive the "must not exist" assertion below.
 *
 * Extended again by P-15 (docs/tasks/P-15-derived-prices.md):
 * `2026_09_25_000007_drop_price_used_price_article_from_catalogue_products`
 * landed on top of those six, so `--step` is now 7 — the same reason as
 * above, one migration further out. That migration's own `down()` is
 * proven separately, in `CatalogueProductPricesMigrationRollbackTest`; this
 * test only needs the count right so its own six tables still round-trip.
 *
 * Extended again by P-16 (docs/tasks/P-16-product-images.md):
 * `2026_09_25_000008_create_catalogue_images_table` and
 * `2026_09_25_000009_create_catalogue_variant_image_table` landed on top of
 * those seven, so `--step` became 9. Neither adds a table this test tracks
 * — their own round trip is proven separately, in
 * `CatalogueImageMigrationRollbackTest` — this test again only needs the
 * count right so its own five tables still round-trip underneath them.
 *
 * Extended again by E-08 (docs/tasks/E-08-images-from-derivatives.md):
 * `2026_09_25_000010_add_source_to_catalogue_images_table` landed on top of
 * those nine, so `--step` is now 10 — same reason as every extension above,
 * one migration further out. Its own `down()` is proven separately, in
 * `CatalogueImageSourceMigrationRollbackTest`.
 *
 * Extended again by P-17 (docs/tasks/P-17-drop-store-product-id.md):
 * `2026_09_26_000001_drop_store_product_id_from_catalogue_products` landed on
 * top of those ten, so `--step` is now 11 — same reason as every extension
 * above, one migration further out. Its own `down()` is proven separately, in
 * `CatalogueStoreProductIdMigrationRollbackTest`.
 *
 * Extended again by P-23 (docs/tasks/P-23-delete-product.md):
 * `2026_09_26_000002_cascade_rental_tariffs_catalogue_product_id` landed on
 * top of those eleven, making it 12. It only changes an `ON DELETE` rule on
 * `rental_tariffs`, a table this test does not track, and its own `down()`
 * is proven separately, in
 * `CascadeRentalTariffsCatalogueProductIdMigrationRollbackTest`.
 *
 * Extended again by P-27 (docs/tasks/P-27-category-children.md):
 * `2026_09_27_000001_restrict_catalogue_categories_parent_id` landed on top
 * of those twelve, making it 13. It only changes an `ON DELETE` rule on
 * `catalogue_categories`, a table this test does not track (it does not
 * assert anything about `parent_id`), and its own `down()` is proven
 * separately, in `RestrictCatalogueCategoriesParentIdMigrationRollbackTest`.
 *
 * Extended again by `P-31` (docs/tasks/P-31-attribute-schema.md):
 * `2026_09_27_000002`–`000010` (nine migrations: the characteristic schema —
 * `catalogue_product_types`, its translations, `catalogue_products`' new
 * `catalogue_product_type_id`, `catalogue_attributes`, its translations,
 * `catalogue_type_attribute`, `catalogue_attribute_value_options`, its
 * translations, and `catalogue_attribute_values`) landed on top of those
 * thirteen, so `--step` became 22; P-32's
 * `2026_09_27_000011_add_slug_to_catalogue_categories_table` landed on top
 * of those, so it is now 23 — same reason as every extension above,
 * nine migrations further out this time. One of the nine
 * (`catalogue_attribute_values`) has a foreign key onto
 * `catalogue_product_variants`, a table this test *does* track, but rollback
 * order undoes it first (it is the newer migration), so the round trip
 * below is unaffected. None of the nine is asserted on here; their own
 * schema and round trip are proven separately, in
 * `CatalogueAttributeSchemaTest` and
 * `CatalogueAttributeSchemaMigrationRollbackTest`.
 *
 * Deliberately does *not* use `RefreshDatabase`: `migrate`/`migrate:rollback`
 * issue DDL, which implicitly commits in MariaDB and would break that
 * trait's wrapping transaction. The test restores the schema to fully
 * migrated before it returns, so it leaves the database exactly as every
 * other (`RefreshDatabase`-based) test expects to find it.
 */
class CatalogueVariantMigrationRollbackTest extends TestCase
{
    private const TABLES = [
        'suppliers',
        'catalogue_product_variants',
        'catalogue_variant_translations',
        'catalogue_variant_stocks',
        'catalogue_variant_supplier_stocks',
    ];

    protected function tearDown(): void
    {
        // Whatever happens in the test body, leave the database fully
        // migrated for every test that runs after this one.
        Artisan::call('migrate');

        parent::tearDown();
    }

    public function test_rolling_back_and_remigrating_the_five_p14_tables_reproduces_the_schema(): void
    {
        Artisan::call('migrate');

        foreach (self::TABLES as $table) {
            $this->assertTrue(Schema::hasTable($table), "{$table} must exist after migrate");
        }

        $exitCode = Artisan::call('migrate:rollback', ['--step' => 30]);
        $this->assertSame(0, $exitCode, Artisan::output());

        foreach (self::TABLES as $table) {
            $this->assertFalse(Schema::hasTable($table), "{$table} must not exist after rolling back the P-14 + E-06 + P-15 + P-16 + E-08 + P-17 + P-23 + P-27 + P-31 migrations");
        }

        $exitCode = Artisan::call('migrate');
        $this->assertSame(0, $exitCode, Artisan::output());

        foreach (self::TABLES as $table) {
            $this->assertTrue(Schema::hasTable($table), "{$table} must exist again after re-migrating");
        }

        // Structure, not just presence: the foreign keys, cascade and the
        // two unique pairs the card requires must all have survived the
        // round trip identically.
        $this->assertTrue(Schema::hasColumn('catalogue_product_variants', 'legacy_id'));
        $this->assertTrue(
            collect(Schema::getIndexes('catalogue_product_variants'))
                ->contains(fn (array $i) => $i['unique'] && $i['columns'] === ['legacy_id']),
            'catalogue_product_variants.legacy_id must stay unique after the round trip'
        );
        $this->assertTrue(
            collect(Schema::getIndexes('catalogue_variant_translations'))
                ->contains(fn (array $i) => $i['unique'] && $i['columns'] === ['catalogue_product_variant_id', 'locale']),
            'catalogue_variant_translations must keep its (variant, locale) unique after the round trip'
        );
        $this->assertTrue(
            collect(Schema::getIndexes('catalogue_variant_stocks'))
                ->contains(fn (array $i) => $i['unique'] && $i['columns'] === ['catalogue_product_variant_id', 'location_id']),
            'catalogue_variant_stocks must keep its (variant, location) unique after the round trip'
        );
        $this->assertTrue(
            collect(Schema::getIndexes('catalogue_variant_supplier_stocks'))
                ->contains(fn (array $i) => $i['unique'] && $i['columns'] === ['catalogue_product_variant_id', 'supplier_id']),
            'catalogue_variant_supplier_stocks must keep its (variant, supplier) unique after the round trip'
        );
        // E-06: suppliers.legacy_id must come back unique, not merely
        // indexed — the whole point of migration 000006.
        $this->assertTrue(
            collect(Schema::getIndexes('suppliers'))
                ->contains(fn (array $i) => $i['unique'] && $i['columns'] === ['legacy_id']),
            'suppliers.legacy_id must stay unique after the round trip'
        );
    }
}
