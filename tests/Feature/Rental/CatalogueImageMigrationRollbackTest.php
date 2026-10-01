<?php

namespace Tests\Feature\Rental;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * P-16 (docs/tasks/P-16-product-images.md), "Готово, коли": `down()` must
 * be proven, and the proof must live in the repository rather than a chat
 * transcript (docs/tasks/README.md, "доказ down() у репозиторії"). This
 * runs `2026_09_25_000008_create_catalogue_images_table` and
 * `2026_09_25_000009_create_catalogue_variant_image_table` backwards and
 * forwards against the real test database and asserts the schema on both
 * sides, rather than trusting `dropIfExists` is correct by inspection.
 *
 * `--step => 16` covers these two migrations plus E-08's
 * `2026_09_25_000010_add_source_to_catalogue_images_table`, which landed on
 * top of them, P-17's
 * `2026_09_26_000001_drop_store_product_id_from_catalogue_products`, which
 * landed on top of that, P-23's
 * `2026_09_26_000002_cascade_rental_tariffs_catalogue_product_id`, which
 * landed on top of that, P-27's
 * `2026_09_27_000001_restrict_catalogue_categories_parent_id`, which landed
 * on top of that, and P-31's (docs/tasks/P-31-attribute-schema.md) nine
 * `2026_09_27_000002`–`000010` migrations, which landed on top of that —
 * counting back from HEAD, same reasoning as the sibling rollback tests
 * (`CatalogueVariantMigrationRollbackTest`,
 * `CatalogueProductPricesMigrationRollbackTest`): it was 2 until E-08, 3
 * until P-17, 4 until P-23, 5 until P-27, 6 until P-31, and needs bumping
 * again the moment a later migration lands on top of these two. Rolling the
 * P-31, source-add, store_product_id, tariff-cascade and
 * category-parent-FK migrations back along with the two `CREATE TABLE`s is
 * harmless here — the assertions below only check the schema
 * `2026_09_25_000008`/`000009` themselves defined, and none of P-31's new
 * tables have a foreign key pointing at `catalogue_images` or
 * `catalogue_variant_image`; `source`'s own round trip is proven
 * separately, in `CatalogueImageSourceMigrationRollbackTest`.
 *
 * Deliberately does *not* use `RefreshDatabase`: `migrate`/`migrate:rollback`
 * issue DDL, which implicitly commits in MariaDB and would break that
 * trait's wrapping transaction. The test restores the schema to fully
 * migrated before it returns, so it leaves the database exactly as every
 * other (`RefreshDatabase`-based) test expects to find it.
 */
class CatalogueImageMigrationRollbackTest extends TestCase
{
    private const TABLES = [
        'catalogue_images',
        'catalogue_variant_image',
    ];

    protected function tearDown(): void
    {
        // Whatever happens in the test body, leave the database fully
        // migrated for every test that runs after this one.
        Artisan::call('migrate');

        parent::tearDown();
    }

    public function test_rolling_back_and_remigrating_the_two_p16_tables_reproduces_the_schema(): void
    {
        Artisan::call('migrate');

        foreach (self::TABLES as $table) {
            $this->assertTrue(Schema::hasTable($table), "{$table} must exist after migrate");
        }

        $exitCode = Artisan::call('migrate:rollback', ['--step' => 27]);
        $this->assertSame(0, $exitCode, Artisan::output());

        foreach (self::TABLES as $table) {
            $this->assertFalse(Schema::hasTable($table), "{$table} must not exist after rolling back the P-16 migrations");
        }

        $exitCode = Artisan::call('migrate');
        $this->assertSame(0, $exitCode, Artisan::output());

        foreach (self::TABLES as $table) {
            $this->assertTrue(Schema::hasTable($table), "{$table} must exist again after re-migrating");
        }

        // Structure, not just presence.
        $this->assertTrue(
            collect(Schema::getIndexes('catalogue_images'))
                ->contains(fn (array $i) => $i['unique'] && $i['columns'] === ['legacy_id']),
            'catalogue_images.legacy_id must stay unique after the round trip'
        );
        $this->assertTrue(
            collect(Schema::getIndexes('catalogue_variant_image'))
                ->contains(fn (array $i) => $i['unique'] && $i['columns'] === ['catalogue_product_variant_id', 'catalogue_image_id']),
            'catalogue_variant_image must keep its (variant, image) unique after the round trip'
        );

        $imageColumns = collect(Schema::getColumns('catalogue_images'))->keyBy('name');
        $this->assertFalse($imageColumns['catalogue_product_id']['nullable'], 'catalogue_images.catalogue_product_id must stay NOT NULL');
        $this->assertFalse($imageColumns['path']['nullable'], 'catalogue_images.path must stay NOT NULL');
        $this->assertFalse($imageColumns['original_filename']['nullable'], 'catalogue_images.original_filename must stay NOT NULL');
        $this->assertFalse($imageColumns['ext']['nullable'], 'catalogue_images.ext must stay NOT NULL');
        $this->assertTrue($imageColumns['width']['nullable'], 'catalogue_images.width must stay nullable');
        $this->assertTrue($imageColumns['height']['nullable'], 'catalogue_images.height must stay nullable');
        $this->assertTrue($imageColumns['size']['nullable'], 'catalogue_images.size must stay nullable');
        $this->assertFalse($imageColumns['sort']['nullable'], 'catalogue_images.sort must stay NOT NULL');
        $this->assertTrue($imageColumns['legacy_id']['nullable'], 'catalogue_images.legacy_id must stay nullable');
    }
}
