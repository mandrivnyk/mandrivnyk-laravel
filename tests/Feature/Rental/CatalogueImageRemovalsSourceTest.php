<?php

namespace Tests\Feature\Rental;

use App\Modules\Rental\Models\CatalogueImageRemoval;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\RollsBackMigrationFiles;
use Tests\TestCase;

/**
 * P-56: `catalogue_image_removals.source` and the unique pair (source, legacy_id).
 * No RefreshDatabase (DDL commits implicitly in MariaDB); rows are cleaned up.
 *
 * The rollback list holds this file alone: it is the newest migration on the
 * table, and the file it alters (000006) is older and stays in place.
 */
class CatalogueImageRemovalsSourceTest extends TestCase
{
    use RollsBackMigrationFiles;

    private const MIGRATION = '2026_10_01_000008_add_source_to_catalogue_image_removals_table';

    protected function tearDown(): void
    {
        Artisan::call('migrate');
        DB::table('catalogue_image_removals')->where('legacy_id', '>=', 9_100_000)->delete();

        parent::tearDown();
    }

    private function migrateTheFileAfresh(): void
    {
        $this->rollBackMigrationFiles([self::MIGRATION]);
        $this->assertSame(0, Artisan::call('migrate'), Artisan::output());
    }

    public function test_source_is_varchar_16_not_null_and_has_no_default(): void
    {
        $this->migrateTheFileAfresh();
        $source = collect(Schema::getColumns('catalogue_image_removals'))->keyBy('name')['source'];

        $this->assertSame('varchar(16)', $source['type']);
        $this->assertFalse($source['nullable']);
        $this->assertNull($source['default'], 'a default source is the collision coming back');
    }

    public function test_uniqueness_is_on_the_pair_and_the_single_legacy_id_unique_is_gone(): void
    {
        $this->migrateTheFileAfresh();
        $unique = collect(Schema::getIndexes('catalogue_image_removals'))->where('unique', true)->where('primary', false);

        $this->assertSame([['source', 'legacy_id']], $unique->pluck('columns')->all());
    }

    public function test_the_same_legacy_id_may_be_traced_once_per_source(): void
    {
        $this->migrateTheFileAfresh();
        CatalogueImageRemoval::create(['source' => 'product', 'legacy_id' => 9_100_001, 'removed_at' => now()]);
        CatalogueImageRemoval::create(['source' => 'category', 'legacy_id' => 9_100_001, 'removed_at' => now()]);

        $this->assertSame(2, CatalogueImageRemoval::where('legacy_id', 9_100_001)->count());
    }

    public function test_two_rows_with_the_same_pair_fail(): void
    {
        $this->migrateTheFileAfresh();
        CatalogueImageRemoval::create(['source' => 'category', 'legacy_id' => 9_100_002, 'removed_at' => now()]);

        $this->expectException(QueryException::class);
        CatalogueImageRemoval::create(['source' => 'category', 'legacy_id' => 9_100_002, 'removed_at' => now()]);
    }

    public function test_a_row_without_a_source_is_refused(): void
    {
        $this->migrateTheFileAfresh();

        $this->expectException(QueryException::class);
        DB::table('catalogue_image_removals')->insert(['legacy_id' => 9_100_003, 'removed_at' => now()]);
    }

    public function test_migrating_up_marks_existing_rows_as_product(): void
    {
        $this->rollBackMigrationFiles([self::MIGRATION]);
        DB::table('catalogue_image_removals')->insert(['legacy_id' => 9_100_004, 'removed_at' => now()]);

        $this->assertSame(0, Artisan::call('migrate'), Artisan::output());

        $this->assertSame('product', DB::table('catalogue_image_removals')->where('legacy_id', 9_100_004)->value('source'));
    }

    public function test_rolling_back_restores_the_old_shape_and_drops_category_traces(): void
    {
        $this->migrateTheFileAfresh();
        CatalogueImageRemoval::create(['source' => 'product', 'legacy_id' => 9_100_005, 'removed_at' => now()]);
        CatalogueImageRemoval::create(['source' => 'category', 'legacy_id' => 9_100_006, 'removed_at' => now()]);

        $this->rollBackMigrationFiles([self::MIGRATION]);

        $this->assertFalse(Schema::hasColumn('catalogue_image_removals', 'source'));
        $unique = collect(Schema::getIndexes('catalogue_image_removals'))->where('unique', true)->where('primary', false);
        $this->assertSame([['legacy_id']], $unique->pluck('columns')->all());
        $this->assertSame([9_100_005], DB::table('catalogue_image_removals')->where('legacy_id', '>=', 9_100_000)->pluck('legacy_id')->map(fn ($i) => (int) $i)->all());

        $this->assertSame(0, Artisan::call('migrate'), Artisan::output());
        $this->assertTrue(Schema::hasColumn('catalogue_image_removals', 'source'));
    }
}
