<?php

namespace Tests\Feature\Rental;

use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueCategoryImage;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\RollsBackMigrationFiles;
use Tests\TestCase;

/**
 * P-51: `catalogue_category_images`. No RefreshDatabase (DDL commits implicitly
 * in MariaDB); the test removes its own rows. The rollback list holds the file
 * alone: no later migration references this table, and `catalogue_categories`
 * is older, so it is not rolled back first.
 */
class CatalogueCategoryImagesTest extends TestCase
{
    use RollsBackMigrationFiles;

    private const MIGRATION = '2026_10_01_000007_create_catalogue_category_images_table';

    protected function tearDown(): void
    {
        Artisan::call('migrate');
        DB::table('catalogue_category_images')->where('legacy_id', '>=', 9_000_000)->orWhere('path', 'like', 'p51-%')->delete();
        DB::table('catalogue_categories')->where('slug', 'like', 'p51-%')->delete();

        parent::tearDown();
    }

    private function migrateTheFileAfresh(): void
    {
        Artisan::call('migrate');
        $this->rollBackMigrationFiles([self::MIGRATION]);
        $this->assertSame(0, Artisan::call('migrate'), Artisan::output());
    }

    private function category(string $slug): CatalogueCategory
    {
        return CatalogueCategory::create(['slug' => $slug, 'sort' => 0, 'is_active' => true]);
    }

    private function image(CatalogueCategory $category, array $extra = []): CatalogueCategoryImage
    {
        return CatalogueCategoryImage::create($extra + [
            'catalogue_category_id' => $category->id,
            'path' => 'p51-'.uniqid().'.jpg',
            'original_filename' => 'a.jpg',
            'ext' => 'jpg',
        ]);
    }

    public function test_the_table_has_exactly_the_documented_columns(): void
    {
        $this->migrateTheFileAfresh();
        $columns = collect(Schema::getColumns('catalogue_category_images'))->keyBy('name');

        $this->assertSame(
            ['id', 'catalogue_category_id', 'path', 'original_filename', 'ext', 'width', 'height', 'size', 'source', 'legacy_id', 'created_at', 'updated_at'],
            $columns->keys()->all(),
        );
        foreach (['catalogue_category_id', 'path', 'original_filename', 'ext', 'source'] as $name) {
            $this->assertFalse($columns[$name]['nullable'], "$name is NOT NULL");
        }
        foreach (['width', 'height', 'size', 'legacy_id'] as $name) {
            $this->assertTrue($columns[$name]['nullable'], "$name is nullable");
        }
        foreach (['width', 'height', 'size'] as $name) {
            $this->assertStringContainsString('int', $columns[$name]['type']);
            $this->assertStringContainsString('unsigned', $columns[$name]['type']);
        }
        $this->assertStringContainsString('bigint', $columns['catalogue_category_id']['type']);
        $this->assertStringContainsString('bigint', $columns['legacy_id']['type']);
        $this->assertStringContainsString('unsigned', $columns['legacy_id']['type']);
        $this->assertSame('varchar(255)', $columns['path']['type']);
        $this->assertSame('varchar(255)', $columns['original_filename']['type']);
        $this->assertSame('varchar(8)', $columns['ext']['type']);
        $this->assertSame('varchar(16)', $columns['source']['type']);
        $this->assertStringContainsString('original', (string) $columns['source']['default']);

        $foreignKeys = Schema::getForeignKeys('catalogue_category_images');
        $this->assertCount(1, $foreignKeys, 'only the category may be a foreign key');
        $this->assertSame(['catalogue_category_id'], $foreignKeys[0]['columns']);
        $this->assertSame('catalogue_categories', $foreignKeys[0]['foreign_table']);
        $this->assertSame('cascade', strtolower($foreignKeys[0]['on_delete']));

        $indexes = collect(Schema::getIndexes('catalogue_category_images'));
        $this->assertTrue($indexes->first(fn ($i) => $i['columns'] === ['catalogue_category_id'])['unique'] ?? false, 'category must be unique');
        $this->assertTrue($indexes->first(fn ($i) => $i['columns'] === ['legacy_id'])['unique'] ?? false, 'legacy_id must be unique');
    }

    public function test_a_category_cannot_have_a_second_image(): void
    {
        $this->migrateTheFileAfresh();
        $category = $this->category('p51-two');
        $this->image($category);

        $this->expectException(QueryException::class);
        $this->image($category);
    }

    public function test_the_same_legacy_id_cannot_be_recorded_twice(): void
    {
        $this->migrateTheFileAfresh();
        $this->image($this->category('p51-a'), ['legacy_id' => 9_000_001]);

        $this->expectException(QueryException::class);
        $this->image($this->category('p51-b'), ['legacy_id' => 9_000_001]);
    }

    public function test_deleting_the_category_takes_its_image(): void
    {
        $this->migrateTheFileAfresh();
        $category = $this->category('p51-cascade');
        $image = $this->image($category, ['width' => 200, 'height' => 100]);
        $this->assertSame($image->id, $category->image->id);
        $this->assertSame($category->id, $image->category->id);
        $this->assertSame(200, $category->image->width);
        $this->assertSame('original', $image->fresh()->source);

        $category->delete();

        $this->assertSame(0, DB::table('catalogue_category_images')->where('id', $image->id)->count());
    }

    public function test_rolling_back_drops_the_table_and_migrating_brings_it_back(): void
    {
        Artisan::call('migrate');
        $this->assertTrue(Schema::hasTable('catalogue_category_images'));

        $this->rollBackMigrationFiles([self::MIGRATION]);
        $this->assertFalse(Schema::hasTable('catalogue_category_images'), 'down() must drop the table');
        $this->assertTrue(Schema::hasTable('catalogue_categories'), 'rollback must not touch other tables');
        $this->assertTrue(Schema::hasTable('catalogue_images'), 'rollback must not touch other tables');

        $this->assertSame(0, Artisan::call('migrate'), Artisan::output());
        $this->assertTrue(Schema::hasTable('catalogue_category_images'));
    }
}
