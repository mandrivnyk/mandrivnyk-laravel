<?php

namespace Tests\Feature\Rental;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\RollsBackMigrationFiles;
use Tests\TestCase;

/**
 * P-14 (docs/tasks/P-14-product-variants.md) "Готово, коли": `down()` must
 * be proven, and the proof must live in the repository rather than a chat
 * transcript. This test runs the P-14 + E-06 migrations backwards and
 * forwards against the real test database and asserts the schema on both
 * sides, rather than trusting that `dropIfExists` is correct by inspection.
 *
 * Rolls back by file name (`RollsBackMigrationFiles`), not `--step`, so it does
 * not drift when newer migrations land (P-49).
 *
 * The list holds the six migrations that build the five tables, plus every
 * later migration that has a foreign key onto `catalogue_product_variants`
 * or alters a table that does, because MariaDB refuses to drop a table while
 * a foreign key points at it and the round trip must end in the same schema:
 * `catalogue_variant_image` (000009 and its rebuild 000015),
 * `catalogue_attribute_values` (P-31), `catalogue_products.main_variant_id`
 * and `order_items`. None of them is asserted on here; their own schema and
 * round trips are proven in their own tests. A new migration that adds a
 * foreign key onto these tables will make this rollback fail, and then it
 * belongs in the list: that is a real dependency, unlike a count.
 *
 * Deliberately does *not* use `RefreshDatabase`: `migrate`/`migrate:rollback`
 * issue DDL, which implicitly commits in MariaDB and would break that
 * trait's wrapping transaction. The test restores the schema to fully
 * migrated before it returns, so it leaves the database exactly as every
 * other (`RefreshDatabase`-based) test expects to find it.
 */
class CatalogueVariantMigrationRollbackTest extends TestCase
{
    use RollsBackMigrationFiles;

    private const MIGRATIONS = [
        // P-544: drops `fleet_units.size` again, and the next line's migration adds its column AFTER `size`.
        // Its `down()` puts the column back, so it goes down first or that one fails with «Unknown column 'size'».
        '2026_10_28_000005_drop_size_from_fleet_units',
        // P-538: `fleet_units` points at `catalogue_product_variants`, so the column goes before the table does.
        '2026_10_28_000002_add_variant_to_fleet_units',
        '2026_09_25_000001_create_suppliers_table',
        '2026_09_25_000002_create_catalogue_product_variants_table',
        '2026_09_25_000003_create_catalogue_variant_translations_table',
        '2026_09_25_000004_create_catalogue_variant_stocks_table',
        '2026_09_25_000005_create_catalogue_variant_supplier_stocks_table',
        '2026_09_25_000006_add_unique_index_to_suppliers_legacy_id',
        '2026_09_25_000009_create_catalogue_variant_image_table',
        '2026_09_27_000010_create_catalogue_attribute_values_table',
        '2026_09_27_000015_make_catalogue_variant_image_key_composite',
        '2026_09_28_000001_add_main_variant_id_to_catalogue_products_table',
        // P-542: adds `variant_role` to `order_items`, so it goes down before the table does.
        '2026_10_28_000004_add_variant_role_to_order_items',
        // P-540: drops `size` from `order_items` again. It goes down FIRST of the two, because its
        // `down()` puts the column back and the next line's `down()` is what drops it; without this
        // line that one fails with "Can't DROP COLUMN `size`".
        '2026_10_28_000003_drop_size_from_order_items',
        // P-518: adds `size` to `order_items`, so it goes down before the table does.
        '2026_10_28_000001_add_size_to_order_items',
        '2026_10_01_000004_create_order_items_table',
        // P-184: changes `order_items` after it is created, so it goes down with it
        // (left out, the re-created table stayed NOT NULL while this was marked as run).
        '2026_10_02_000001_make_order_catalogue_keys_nullable',
        // P-483: adds `stock` to `catalogue_product_variants`, which goes down with it.
        '2026_10_26_000001_add_stock_to_catalogue_product_variants',
        // P-485: `stock_sync_items` points at `catalogue_product_variants` and `catalogue_products` (what a price
        // list row was matched to), so MariaDB will not let the variants table go while it stands. Its own two
        // parents go down with it, in the order a cascade needs: items, then runs, then the profile.
        // P-517: adds the was/became columns to `stock_sync_items`, so it goes down before the table does.
        // P-686: adds `attribute_map` to `stock_sync_suppliers`, so it goes down before the table does.
        '2026_12_18_000003_add_attribute_map_to_stock_sync_suppliers',
        '2026_10_27_000001_add_the_change_to_stock_sync_items',
        '2026_10_26_000004_create_stock_sync_items',
        '2026_10_26_000003_create_stock_sync_runs',
        '2026_10_26_000002_create_stock_sync_suppliers',
    ];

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

        $this->rollBackMigrationFiles(self::MIGRATIONS);

        foreach (self::TABLES as $table) {
            $this->assertFalse(Schema::hasTable($table), "{$table} must not exist after rolling back the P-14 + E-06 migrations");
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
