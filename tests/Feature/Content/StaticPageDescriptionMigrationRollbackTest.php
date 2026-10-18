<?php

namespace Tests\Feature\Content;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\RollsBackMigrationFiles;
use Tests\TestCase;

/**
 * P-346: the migration that adds the page's own meta description goes backwards and forwards and
 * `down()` removes exactly that column. Not `RefreshDatabase`: DDL commits implicitly.
 */
class StaticPageDescriptionMigrationRollbackTest extends TestCase
{
    use RollsBackMigrationFiles;

    private const MIGRATIONS = ['2026_10_18_000004_add_description_to_static_page_translations'];

    protected function tearDown(): void
    {
        Artisan::call('migrate');

        parent::tearDown();
    }

    public function test_rolling_back_removes_only_the_description_column_and_migrating_restores_it(): void
    {
        Artisan::call('migrate');
        $before = Schema::getColumnListing('static_page_translations');
        $this->assertContains('description', $before);

        $this->rollBackMigrationFiles(self::MIGRATIONS);

        $this->assertSame(array_values(array_diff($before, ['description'])), Schema::getColumnListing('static_page_translations'));
        $this->assertTrue(Schema::hasTable('static_pages'));

        $this->assertSame(0, Artisan::call('migrate'), Artisan::output());
        $this->assertContains('description', Schema::getColumnListing('static_page_translations'));
    }
}
