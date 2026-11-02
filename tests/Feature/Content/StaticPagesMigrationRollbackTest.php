<?php

namespace Tests\Feature\Content;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\RollsBackMigrationFiles;
use Tests\TestCase;

/**
 * P-308: the static pages migration goes backwards and forwards on the test database and
 * `down()` removes exactly what `up()` added. Not `RefreshDatabase`: DDL commits implicitly.
 */
class StaticPagesMigrationRollbackTest extends TestCase
{
    use RollsBackMigrationFiles;

    /**
     * P-346: the description column is added to the table this one creates, so it goes back first. P-550: so does the
     * ownership mark with the table of events, which holds a foreign key to `static_pages`.
     */
    // Newest first: every migration that touches these tables, or the roll-back drops the table out from under a
    // later one and `migrate` - which only runs what it has not run - brings it back WITHOUT that one's column.
    // P-597 added the fourth.
    private const MIGRATIONS = ['2026_11_02_000001_add_the_info_strip_flag_to_static_pages', '2026_10_29_000002_add_ownership_and_events_to_static_pages', '2026_10_18_000004_add_description_to_static_page_translations', '2026_10_17_000001_create_static_pages_tables'];

    protected function tearDown(): void
    {
        Artisan::call('migrate');

        parent::tearDown();
    }

    public function test_rolling_back_and_remigrating_reproduces_the_schema(): void
    {
        Artisan::call('migrate');
        $others = array_values(array_diff(collect(Schema::getTables(DB::connection()->getDatabaseName()))->pluck('name')->all(), ['static_pages', 'static_page_translations', 'static_page_events']));
        $this->assertTrue(Schema::hasTable('static_pages'));
        $this->assertTrue(Schema::hasTable('static_page_translations'));

        $this->rollBackMigrationFiles(self::MIGRATIONS);

        $this->assertFalse(Schema::hasTable('static_pages'));
        $this->assertFalse(Schema::hasTable('static_page_translations'));
        $after = collect(Schema::getTables(DB::connection()->getDatabaseName()))->pluck('name')->all();
        sort($others);
        sort($after);
        $this->assertSame($others, $after, 'down() removes exactly the three tables the migrations added');

        $this->assertSame(0, Artisan::call('migrate'), Artisan::output());

        $this->assertTrue(collect(Schema::getIndexes('static_pages'))->contains(fn ($i) => $i['unique'] && $i['columns'] === ['legacy_id']));
        $unique = collect(Schema::getIndexes('static_page_translations'))->filter(fn ($i) => $i['unique'])->pluck('columns')->all();
        $this->assertContains(['legacy_id'], $unique);
        $this->assertContains(['static_page_id', 'locale'], $unique);
        $this->assertContains(['locale', 'slug'], $unique);
    }
}
