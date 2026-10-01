<?php

namespace Tests\Feature\Rental;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\RollsBackMigrationFiles;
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
 * Rolls back by file name (`RollsBackMigrationFiles`), not `--step`, so it does
 * not drift when newer migrations land (P-49).
 *
 * Besides the two `CREATE TABLE`s the list names the migrations that alter
 * those tables or whose `down()` cannot run without them, so the round trip
 * ends in the same schema it started from:
 * - `2026_09_25_000010` adds `catalogue_images.source`;
 * - `2026_09_27_000013` narrows that column;
 * - `2026_09_27_000015` rebuilds the key of `catalogue_variant_image`;
 * - `2026_10_01_000002` (P-44) removed `catalogue_products.status`, which
 *   `000013`'s `down()` still alters, so it has to be rolled back first.
 *
 * Deliberately does *not* use `RefreshDatabase`: `migrate`/`migrate:rollback`
 * issue DDL, which implicitly commits in MariaDB and would break that
 * trait's wrapping transaction. The test restores the schema to fully
 * migrated before it returns, so it leaves the database exactly as every
 * other (`RefreshDatabase`-based) test expects to find it.
 */
class CatalogueImageMigrationRollbackTest extends TestCase
{
    use RollsBackMigrationFiles;

    private const MIGRATIONS = [
        '2026_09_25_000008_create_catalogue_images_table',
        '2026_09_25_000009_create_catalogue_variant_image_table',
        '2026_09_25_000010_add_source_to_catalogue_images_table',
        '2026_09_27_000013_shrink_short_domain_string_columns',
        '2026_09_27_000015_make_catalogue_variant_image_key_composite',
        '2026_10_01_000002_split_status_into_two_axes_on_catalogue_products_table',
    ];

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

        $this->rollBackMigrationFiles(self::MIGRATIONS);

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
