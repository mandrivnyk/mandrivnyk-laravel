<?php

namespace Tests\Feature\Content;

use App\Modules\Content\Models\StaticPage;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\RollsBackMigrationFiles;
use Tests\TestCase;

/**
 * P-597: the migration that makes the set of information pages the owner's goes backwards and forwards, and takes
 * exactly one column with it. Not `RefreshDatabase`: DDL commits implicitly.
 *
 * It also SEEDS, and that is the half worth holding: the eight pages of the old config come out flagged and in the
 * live site's own order, so the storefront looks the same the minute after the deploy as the minute before.
 */
class StaticPagesInfoStripMigrationRollbackTest extends TestCase
{
    use RollsBackMigrationFiles;

    private const MIGRATIONS = ['2026_11_02_000001_add_the_info_strip_flag_to_static_pages'];

    /** The set the config held until this migration, in its own order. */
    private const WAS_IN_CONFIG = [20, 6, 2, 3, 7, 8, 1, 22];

    protected function tearDown(): void
    {
        DB::table('static_page_translations')->delete();
        DB::table('static_pages')->delete();
        Artisan::call('migrate');

        parent::tearDown();
    }

    public function test_rolling_back_removes_only_the_flag_and_migrating_puts_it_back(): void
    {
        Artisan::call('migrate');
        $before = Schema::getColumnListing('static_pages');
        $this->assertContains('in_info_strip', $before);

        $this->rollBackMigrationFiles(self::MIGRATIONS);

        $this->assertSame(array_values(array_diff($before, ['in_info_strip'])), Schema::getColumnListing('static_pages'));
        $this->assertTrue(Schema::hasTable('static_page_translations'), 'and nothing else went with it');

        $this->assertSame(0, Artisan::call('migrate'), Artisan::output());
        $this->assertContains('in_info_strip', Schema::getColumnListing('static_pages'));
    }

    public function test_it_seeds_the_set_the_config_used_to_hold_and_leaves_the_rest_alone(): void
    {
        $this->rollBackMigrationFiles(self::MIGRATIONS);

        // The pages as they stand on dev (measured 2026-11-02): the eight of the strip, two hidden ones that are
        // not in it, and the `sort` tie that used to put 22 before 1.
        $sorts = [20 => 1, 4 => 2, 6 => 3, 2 => 4, 3 => 5, 7 => 6, 5 => 7, 8 => 10, 22 => 10, 1 => 12];
        foreach ($sorts as $legacyId => $sort) {
            DB::table('static_pages')->insert([
                'legacy_id' => $legacyId, 'is_published' => in_array($legacyId, [4, 5], true) ? 0 : 1,
                'sort' => $sort, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $this->assertSame(0, Artisan::call('migrate'), Artisan::output());

        $flagged = StaticPage::query()->where('in_info_strip', true)->orderBy('sort')->orderBy('id')->pluck('legacy_id')->all();
        $this->assertSame(self::WAS_IN_CONFIG, array_map('intval', $flagged), 'the same eight, in the same order as the live site');

        // Everything else is left where it was - the migration flags and settles three numbers, it does not tidy.
        $this->assertSame(2, StaticPage::query()->where('in_info_strip', false)->count());
        $this->assertSame(2, (int) StaticPage::query()->where('legacy_id', 4)->value('sort'), 'a page outside the strip keeps its place');
    }
}
