<?php

namespace Tests\Feature\Rental;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\RollsBackMigrationFiles;
use Tests\TestCase;

/**
 * P-90: the three category-field migrations go back and forth on the test
 * database, listed by file name (`RollsBackMigrationFiles`). Not
 * `RefreshDatabase`: DDL commits implicitly in MariaDB.
 */
class CategoryFieldsMigrationRollbackTest extends TestCase
{
    use RollsBackMigrationFiles;

    private const MIGRATIONS = [
        '2026_10_04_000006_add_listing_flags_to_catalogue_categories_table',
        '2026_10_04_000007_add_seo_keywords_to_catalogue_category_translations_table',
        '2026_10_04_000008_create_catalogue_category_filter_table',
    ];

    protected function tearDown(): void
    {
        Artisan::call('migrate');

        parent::tearDown();
    }

    public function test_rolling_back_and_remigrating_reproduces_the_schema(): void
    {
        Artisan::call('migrate');
        $this->assertTrue(Schema::hasColumns('catalogue_categories', ['includes_subcategory_products', 'show_on_homepage']));
        $this->assertTrue(Schema::hasColumn('catalogue_category_translations', 'seo_keywords'));
        $this->assertTrue(Schema::hasTable('catalogue_category_filter'));

        $this->rollBackMigrationFiles(self::MIGRATIONS);

        $this->assertFalse(Schema::hasColumn('catalogue_categories', 'includes_subcategory_products'));
        $this->assertFalse(Schema::hasColumn('catalogue_categories', 'show_on_homepage'));
        $this->assertFalse(Schema::hasColumn('catalogue_category_translations', 'seo_keywords'));
        $this->assertFalse(Schema::hasTable('catalogue_category_filter'));
        $this->assertTrue(Schema::hasTable('catalogue_categories'), 'the categories table must survive');
        $this->assertTrue(Schema::hasColumn('catalogue_categories', 'slug'), 'earlier columns must survive');

        $this->assertSame(0, Artisan::call('migrate'), Artisan::output());

        $this->assertTrue(Schema::hasColumns('catalogue_categories', ['includes_subcategory_products', 'show_on_homepage']));
        $this->assertTrue(Schema::hasColumn('catalogue_category_translations', 'seo_keywords'));
        $this->assertTrue(
            collect(Schema::getIndexes('catalogue_category_filter'))->contains(fn (array $i) => $i['primary'] && $i['columns'] === ['catalogue_category_id', 'catalogue_attribute_id']),
            'the filter link keeps its composite primary key'
        );
    }

    /**
     * P-90, "чого не переносимо": none of the five fields left behind (nor the
     * kind of a picture, which has one value in legacy) may appear in the schema.
     */
    public function test_nothing_from_the_left_behind_list_is_in_the_schema(): void
    {
        Artisan::call('migrate');

        $forbidden = ['sort_products', 'products_sort', 'routes', 'storefront', 'og', 'type', 'conditions', 'is_dynamic', 'palatki', 'prokat_palatki', 'kind', 'type_image', 'show_main_page'];

        foreach (['catalogue_categories', 'catalogue_category_translations', 'catalogue_category_images'] as $table) {
            foreach ($forbidden as $column) {
                $this->assertFalse(Schema::hasColumn($table, $column), "{$table}.{$column} must not exist (P-90)");
            }
        }
        foreach (['catalogue_category_routes', 'catalogue_category_og', 'catalogue_category_params'] as $table) {
            $this->assertFalse(Schema::hasTable($table), "{$table} must not exist (P-90)");
        }
    }
}
