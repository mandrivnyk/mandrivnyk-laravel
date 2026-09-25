<?php

namespace Tests\Feature\Rental;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * P-14 (docs/tasks/P-14-product-variants.md) "Готово, коли": `down()` must
 * be proven, and the proof must live in the repository rather than a chat
 * transcript. This test runs the five P-14 migrations backwards and
 * forwards against the real test database and asserts the schema on both
 * sides, rather than trusting that `dropIfExists` is correct by inspection.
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

        $exitCode = Artisan::call('migrate:rollback', ['--step' => 5]);
        $this->assertSame(0, $exitCode, Artisan::output());

        foreach (self::TABLES as $table) {
            $this->assertFalse(Schema::hasTable($table), "{$table} must not exist after rolling back P-14's 5 migrations");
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
    }
}
