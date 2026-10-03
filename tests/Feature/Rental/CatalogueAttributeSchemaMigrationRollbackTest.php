<?php

namespace Tests\Feature\Rental;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\RollsBackMigrationFiles;
use Tests\TestCase;

/**
 * P-31 (docs/tasks/P-31-attribute-schema.md), "Готово, коли": `down()` must
 * be proven, and the proof must live in the repository rather than a chat
 * transcript (docs/tasks/README.md, "доказ down() у репозиторії"). This
 * runs the nine `2026_09_27_000002`–`000010` migrations backwards and
 * forwards against the real test database and asserts the schema on both
 * sides, rather than trusting `dropIfExists`/`dropConstrainedForeignId` are
 * correct by inspection — same shape as `CatalogueVariantMigrationRollbackTest`
 * and `CatalogueImageMigrationRollbackTest`.
 *
 * Rolls back by file name (`RollsBackMigrationFiles`), not `--step`, so it does
 * not drift when newer migrations land (P-49).
 *
 * Deliberately does *not* use `RefreshDatabase`: `migrate`/`migrate:rollback`
 * issue DDL, which implicitly commits in MariaDB and would break that
 * trait's wrapping transaction — same reasoning as the sibling rollback
 * tests. The test restores the schema to fully migrated before it returns.
 */
class CatalogueAttributeSchemaMigrationRollbackTest extends TestCase
{
    use RollsBackMigrationFiles;

    private const MIGRATIONS = [
        '2026_09_27_000002_create_catalogue_product_types_table',
        '2026_09_27_000003_create_catalogue_product_type_translations_table',
        '2026_09_27_000004_add_catalogue_product_type_id_to_catalogue_products_table',
        '2026_09_27_000005_create_catalogue_attributes_table',
        '2026_09_27_000006_create_catalogue_attribute_translations_table',
        '2026_09_27_000007_create_catalogue_type_attribute_table',
        '2026_09_27_000008_create_catalogue_attribute_value_options_table',
        '2026_09_27_000009_create_catalogue_attribute_value_option_translations_table',
        '2026_09_27_000010_create_catalogue_attribute_values_table',
        // P-90: the category filter points at catalogue_attributes, so it has to go first.
        '2026_10_04_000008_create_catalogue_category_filter_table',
    ];

    private const TABLES = [
        'catalogue_product_types',
        'catalogue_product_type_translations',
        'catalogue_attributes',
        'catalogue_attribute_translations',
        'catalogue_type_attribute',
        'catalogue_attribute_value_options',
        'catalogue_attribute_value_option_translations',
        'catalogue_attribute_values',
        'catalogue_category_filter',
    ];

    protected function tearDown(): void
    {
        // Whatever happens in the test body, leave the database fully
        // migrated for every test that runs after this one.
        Artisan::call('migrate');

        parent::tearDown();
    }

    public function test_rolling_back_and_remigrating_the_eight_p31_tables_reproduces_the_schema(): void
    {
        Artisan::call('migrate');

        foreach (self::TABLES as $table) {
            $this->assertTrue(Schema::hasTable($table), "{$table} must exist after migrate");
        }
        $this->assertTrue(
            Schema::hasColumn('catalogue_products', 'catalogue_product_type_id'),
            'catalogue_products.catalogue_product_type_id must exist after migrate'
        );

        $this->rollBackMigrationFiles(self::MIGRATIONS);

        foreach (self::TABLES as $table) {
            $this->assertFalse(Schema::hasTable($table), "{$table} must not exist after rolling back the P-31 migrations");
        }
        $this->assertFalse(
            Schema::hasColumn('catalogue_products', 'catalogue_product_type_id'),
            'catalogue_products.catalogue_product_type_id must be gone after rolling back the P-31 migrations'
        );
        // The tables P-31 builds on must survive — only its own eight go.
        $this->assertTrue(Schema::hasTable('catalogue_products'), "catalogue_products itself must not be dropped by P-31's down()");
        $this->assertTrue(Schema::hasTable('catalogue_product_variants'), "catalogue_product_variants itself must not be dropped by P-31's down()");

        $exitCode = Artisan::call('migrate');
        $this->assertSame(0, $exitCode, Artisan::output());

        foreach (self::TABLES as $table) {
            $this->assertTrue(Schema::hasTable($table), "{$table} must exist again after re-migrating");
        }
        $this->assertTrue(
            Schema::hasColumn('catalogue_products', 'catalogue_product_type_id'),
            'catalogue_products.catalogue_product_type_id must come back after re-migrating'
        );

        // Structure, not just presence: the unique keys and the composite
        // primary key the card requires must all have survived the round
        // trip identically.
        $this->assertTrue(
            collect(Schema::getIndexes('catalogue_product_types'))->contains(fn (array $i) => $i['unique'] && $i['columns'] === ['code']),
            'catalogue_product_types.code must stay unique after the round trip'
        );
        $this->assertTrue(
            collect(Schema::getIndexes('catalogue_product_type_translations'))
                ->contains(fn (array $i) => $i['unique'] && $i['columns'] === ['catalogue_product_type_id', 'locale']),
            'catalogue_product_type_translations must keep its (type, locale) unique after the round trip'
        );
        $this->assertTrue(
            collect(Schema::getIndexes('catalogue_attributes'))->contains(fn (array $i) => $i['unique'] && $i['columns'] === ['code']),
            'catalogue_attributes.code must stay unique after the round trip'
        );
        $this->assertTrue(
            collect(Schema::getIndexes('catalogue_attribute_translations'))
                ->contains(fn (array $i) => $i['unique'] && $i['columns'] === ['catalogue_attribute_id', 'locale']),
            'catalogue_attribute_translations must keep its (attribute, locale) unique after the round trip'
        );
        $this->assertTrue(
            collect(Schema::getIndexes('catalogue_type_attribute'))
                ->contains(fn (array $i) => $i['primary'] && $i['columns'] === ['catalogue_product_type_id', 'catalogue_attribute_id']),
            'catalogue_type_attribute must keep its composite (type, attribute) primary key after the round trip'
        );
        $this->assertTrue(
            collect(Schema::getIndexes('catalogue_attribute_value_options'))
                ->contains(fn (array $i) => $i['unique'] && $i['columns'] === ['catalogue_attribute_id', 'value']),
            'catalogue_attribute_value_options must keep its (attribute, value) unique after the round trip'
        );
        $this->assertTrue(
            collect(Schema::getIndexes('catalogue_attribute_value_option_translations'))
                ->contains(fn (array $i) => $i['unique'] && $i['columns'] === ['catalogue_attribute_value_option_id', 'locale']),
            'catalogue_attribute_value_option_translations must keep its (option, locale) unique after the round trip'
        );
        $this->assertTrue(
            collect(Schema::getIndexes('catalogue_attribute_values'))->contains(
                fn (array $i) => $i['unique'] && $i['columns'] === [
                    'catalogue_product_id', 'catalogue_product_variant_id', 'catalogue_attribute_id', 'catalogue_attribute_value_option_id',
                ]
            ),
            'catalogue_attribute_values must keep its four-column unique after the round trip'
        );

        // The RESTRICT-by-default rule on catalogue_products.catalogue_product_type_id
        // (P-31: "тип із товарами не видаляється, як категорія з товарами").
        $row = DB::selectOne(
            'select DELETE_RULE from information_schema.REFERENTIAL_CONSTRAINTS '.
            'where CONSTRAINT_SCHEMA = DATABASE() and TABLE_NAME = ? and CONSTRAINT_NAME = ?',
            ['catalogue_products', 'catalogue_products_catalogue_product_type_id_foreign']
        );
        $this->assertNotNull($row, 'Expected catalogue_products_catalogue_product_type_id_foreign to exist');
        $this->assertSame('RESTRICT', $row->DELETE_RULE, 'catalogue_products.catalogue_product_type_id must restrict on delete per P-31');
    }
}
