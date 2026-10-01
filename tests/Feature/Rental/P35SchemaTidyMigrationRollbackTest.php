<?php

namespace Tests\Feature\Rental;

use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\Location;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\RollsBackMigrationFiles;
use Tests\TestCase;

/**
 * P-35 (docs/tasks/P-35-schema-tidy.md), "Готово, коли": `down()` must be
 * proven, and the proof must live in the repository rather than a chat
 * transcript — same shape as every sibling rollback test in this
 * directory. This runs the four P-35 migrations
 * (`2026_09_27_000012_shrink_catalogue_translations_locale_columns`,
 * `2026_09_27_000013_shrink_short_domain_string_columns`,
 * `2026_09_27_000014_make_catalogue_category_product_key_composite`,
 * `2026_09_27_000015_make_catalogue_variant_image_key_composite` — the
 * fourth arrived after review, `catalogue_variant_image` being the last
 * join table left in the old `id()` + unique-pair shape)
 * backwards and forwards against the real test database and asserts the
 * schema on both sides.
 *
 * Rolls back by file name (`RollsBackMigrationFiles`), not `--step`, so it does
 * not drift when newer migrations land (P-49).
 *
 * Both rollbacks (here and in `test_data_survives_the_round_trip`) name the
 * same files: the four P-35 migrations plus `2026_10_01_000002` (P-44).
 * P-44 removed `catalogue_products.status`, which `000013`'s `down()` still
 * alters, so `000013` cannot be rolled back unless P-44 is rolled back
 * first. Neither call is a sequence check: each one is a single set rolled
 * back in one command.
 *
 * Deliberately does *not* use `RefreshDatabase`: `migrate`/`migrate:rollback`
 * issue DDL, which implicitly commits in MariaDB and would break that
 * trait's wrapping transaction — same reasoning as the sibling rollback
 * tests. The test restores the schema to fully migrated before it
 * returns, and (`test_data_survives_the_round_trip`) inserts and re-reads
 * actual rows rather than only inspecting `information_schema`, to prove
 * the type-narrowing `ALTER TABLE`s in `000012`/`000013` do not corrupt
 * the values they narrow.
 */
class P35SchemaTidyMigrationRollbackTest extends TestCase
{
    use RollsBackMigrationFiles;

    private const MIGRATIONS = [
        '2026_09_27_000012_shrink_catalogue_translations_locale_columns',
        '2026_09_27_000013_shrink_short_domain_string_columns',
        '2026_09_27_000014_make_catalogue_category_product_key_composite',
        '2026_09_27_000015_make_catalogue_variant_image_key_composite',
        '2026_10_01_000002_split_status_into_two_axes_on_catalogue_products_table',
    ];

    protected function tearDown(): void
    {
        // Whatever happens in the test body, leave the database fully
        // migrated for every test that runs after this one.
        Artisan::call('migrate');

        parent::tearDown();
    }

    public function test_rolling_back_and_remigrating_the_four_p35_migrations_reproduces_the_schema(): void
    {
        Artisan::call('migrate');

        $this->assertLocaleColumnsAreVarchar5();
        $this->assertShortDomainColumnsAreNarrow();
        $this->assertCategoryProductHasCompositePrimaryKey();
        $this->assertVariantImageHasCompositePrimaryKey();

        $this->rollBackMigrationFiles(self::MIGRATIONS);

        // 000012/000013 only narrow existing columns — nothing to assert
        // by absence for those two. 000014 removes catalogue_category_product's
        // surrogate id; down() must have put it back.
        $columns = collect(Schema::getColumns('catalogue_category_product'))->keyBy('name');
        $this->assertTrue($columns->has('id'), 'catalogue_category_product.id must be restored by rolling back 000014');
        $this->assertTrue((bool) $columns['id']['auto_increment'], 'catalogue_category_product.id must be AUTO_INCREMENT again');
        $this->assertTrue(
            collect(Schema::getIndexes('catalogue_category_product'))
                ->contains(fn (array $i) => $i['primary'] && $i['columns'] === ['id']),
            'catalogue_category_product must have a plain id primary key again after rolling back 000014'
        );
        $this->assertTrue(
            collect(Schema::getIndexes('catalogue_category_product'))
                ->contains(fn (array $i) => $i['unique'] && ! $i['primary'] && $i['columns'] === ['catalogue_product_id', 'catalogue_category_id']),
            'catalogue_category_product must have its (product, category) unique index back, not a primary key, after rolling back 000014'
        );

        // 000015 does the same for catalogue_variant_image.
        $variantImage = collect(Schema::getColumns('catalogue_variant_image'))->keyBy('name');
        $this->assertTrue($variantImage->has('id'), 'catalogue_variant_image.id must be restored by rolling back 000015');
        $this->assertTrue((bool) $variantImage['id']['auto_increment'], 'catalogue_variant_image.id must be AUTO_INCREMENT again');
        $this->assertTrue(
            collect(Schema::getIndexes('catalogue_variant_image'))
                ->contains(fn (array $i) => $i['unique'] && ! $i['primary'] && $i['columns'] === ['catalogue_product_variant_id', 'catalogue_image_id']),
            'catalogue_variant_image must have its (variant, image) unique index back after rolling back 000015'
        );

        $localeColumns = collect(Schema::getColumns('catalogue_category_translations'))->keyBy('name');
        $this->assertSame('varchar(255)', $localeColumns['locale']['type'], 'catalogue_category_translations.locale must widen back to varchar(255) after rolling back 000012');

        $exitCode = Artisan::call('migrate');
        $this->assertSame(0, $exitCode, Artisan::output());

        $this->assertLocaleColumnsAreVarchar5();
        $this->assertShortDomainColumnsAreNarrow();
        $this->assertCategoryProductHasCompositePrimaryKey();
        $this->assertVariantImageHasCompositePrimaryKey();
    }

    /**
     * Proves 000012 and 000013 narrow their columns' declared width without
     * corrupting the values already in them — the card's "дані не мають
     * зрушити" requirement, checked against actual rows, not just
     * `information_schema`.
     */
    public function test_data_survives_the_round_trip(): void
    {
        Artisan::call('migrate');

        // Deliberately does not use RefreshDatabase (see the class docblock),
        // so nothing here can rely on an implicit rollback either — every
        // row this test creates is removed explicitly in the `finally`
        // block below, run regardless of pass/fail, so a failed assertion
        // never strands fixture rows for the next test in the suite (a
        // fixed slug/code collided across two runs the first time this
        // test was written; both are randomised now as a second layer).
        $unique = str()->random(8);
        $category = null;
        $product = null;
        $location = null;

        try {
            $category = CatalogueCategory::create([
                'sort' => 0,
                'is_active' => true,
            ]);
            DB::table('catalogue_category_translations')->insert([
                'catalogue_category_id' => $category->id,
                'locale' => 'uk',
                'name' => 'Тест '.$unique,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $location = Location::create([
                'code' => 'p35-test-'.$unique,
                'name' => 'Тестова локація',
                'role' => 'customer',
                'address' => 'вул. Тестова, 1',
            ]);

            $product = CatalogueProduct::create([
                'catalogue_category_id' => $category->id,
                'slug' => 'p35-test-product-'.$unique,
                'is_rentable' => true,
                'max_quantity' => 1,
                'servicing_days' => 0,
            ]);

            $pivotBefore = DB::table('catalogue_category_product')->count();
            $product->categories()->attach($category->id, ['sort' => 0]);
            $this->assertSame($pivotBefore + 1, DB::table('catalogue_category_product')->count());

            $this->rollBackMigrationFiles(self::MIGRATIONS);
            Artisan::call('migrate');

            $this->assertSame('uk', DB::table('catalogue_category_translations')->where('catalogue_category_id', $category->id)->value('locale'));
            $this->assertSame('customer', DB::table('locations')->where('id', $location->id)->value('role'));
            $this->assertEquals(1, DB::table('catalogue_products')->where('id', $product->id)->value('is_rentable'));
            $this->assertTrue(
                DB::table('catalogue_category_product')
                    ->where('catalogue_product_id', $product->id)
                    ->where('catalogue_category_id', $category->id)
                    ->exists()
            );

            // The composite key rejects a duplicate pair the same way the
            // old unique index did.
            $duplicateRejected = false;
            try {
                DB::table('catalogue_category_product')->insert([
                    'catalogue_product_id' => $product->id,
                    'catalogue_category_id' => $category->id,
                    'sort' => 99,
                ]);
            } catch (QueryException $e) {
                $duplicateRejected = true;
            }
            $this->assertTrue($duplicateRejected, 'catalogue_category_product must still reject a duplicate (product, category) pair after the round trip');
        } finally {
            $product?->delete();
            $category?->delete();
            $location?->delete();
        }
    }

    private function assertLocaleColumnsAreVarchar5(): void
    {
        foreach (['catalogue_category_translations', 'catalogue_product_translations'] as $table) {
            $columns = collect(Schema::getColumns($table))->keyBy('name');
            $this->assertSame('varchar(5)', $columns['locale']['type'], "{$table}.locale must be varchar(5) after migrate");
        }
    }

    private function assertShortDomainColumnsAreNarrow(): void
    {
        // catalogue_products.status was narrowed to varchar(16) here until P-44
        // (2026_10_01_000002) replaced it with two booleans; no longer asserted.

        $currency = collect(Schema::getColumns('rental_tariffs'))->keyBy('name');
        $this->assertSame('varchar(3)', $currency['currency']['type'], 'rental_tariffs.currency must be varchar(3) after migrate');

        $role = collect(Schema::getColumns('locations'))->keyBy('name');
        $this->assertSame('varchar(16)', $role['role']['type'], 'locations.role must be varchar(16) after migrate');

        $source = collect(Schema::getColumns('catalogue_images'))->keyBy('name');
        $this->assertSame('varchar(16)', $source['source']['type'], 'catalogue_images.source must be varchar(16) after migrate');
        $this->assertSame("'original'", $source['source']['default'], 'catalogue_images.source must keep its default after narrowing');
    }

    private function assertVariantImageHasCompositePrimaryKey(): void
    {
        $columns = collect(Schema::getColumns('catalogue_variant_image'))->keyBy('name');
        $this->assertFalse($columns->has('id'), 'catalogue_variant_image.id must be gone after migrate');

        $this->assertTrue(
            collect(Schema::getIndexes('catalogue_variant_image'))
                ->contains(fn (array $i) => $i['primary'] && $i['columns'] === ['catalogue_product_variant_id', 'catalogue_image_id']),
            'catalogue_variant_image must have a composite (variant, image) primary key after migrate'
        );
        $this->assertTrue(
            collect(Schema::getIndexes('catalogue_variant_image'))
                ->contains(fn (array $i) => ! $i['unique'] && $i['columns'] === ['catalogue_product_variant_id', 'sort']),
            'catalogue_variant_image_variant_id_sort_index must survive untouched'
        );
    }

    private function assertCategoryProductHasCompositePrimaryKey(): void
    {
        $columns = collect(Schema::getColumns('catalogue_category_product'))->keyBy('name');
        $this->assertFalse($columns->has('id'), 'catalogue_category_product.id must be gone after migrate');

        $this->assertTrue(
            collect(Schema::getIndexes('catalogue_category_product'))
                ->contains(fn (array $i) => $i['primary'] && $i['columns'] === ['catalogue_product_id', 'catalogue_category_id']),
            'catalogue_category_product must have a composite (product, category) primary key after migrate'
        );
        $this->assertTrue(
            collect(Schema::getIndexes('catalogue_category_product'))
                ->contains(fn (array $i) => ! $i['unique'] && $i['columns'] === ['catalogue_category_id', 'sort']),
            'catalogue_category_product_category_sort_index must survive untouched'
        );
    }
}
