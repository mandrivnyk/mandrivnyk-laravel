<?php

namespace Tests\Feature\Content;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\RollsBackMigrationFiles;
use Tests\TestCase;

/**
 * P-550: the migration that adds the mark of ownership and the journal table goes backwards and forwards, and `down()` removes
 * exactly those two things. Not `RefreshDatabase`: DDL commits implicitly.
 */
class StaticPagesOwnershipMigrationRollbackTest extends TestCase
{
    use RollsBackMigrationFiles;

    private const MIGRATIONS = ['2026_10_29_000002_add_ownership_and_events_to_static_pages'];

    protected function tearDown(): void
    {
        Artisan::call('migrate');

        parent::tearDown();
    }

    public function test_rolling_back_removes_only_the_mark_and_the_journal_and_migrating_restores_them(): void
    {
        Artisan::call('migrate');
        $before = Schema::getColumnListing('static_pages');
        $this->assertContains('ours_since', $before);
        $this->assertTrue(Schema::hasTable('static_page_events'));

        $this->rollBackMigrationFiles(self::MIGRATIONS);

        $this->assertSame(array_values(array_diff($before, ['ours_since'])), Schema::getColumnListing('static_pages'));
        $this->assertFalse(Schema::hasTable('static_page_events'));
        $this->assertTrue(Schema::hasTable('static_page_translations'));

        $this->assertSame(0, Artisan::call('migrate'), Artisan::output());
        $this->assertContains('ours_since', Schema::getColumnListing('static_pages'));
        $this->assertSame(
            ['id', 'actor_id', 'static_page_id', 'page_label', 'type', 'occurred_at', 'note', 'created_at', 'updated_at'],
            Schema::getColumnListing('static_page_events'),
            'a column for a text of a page would make the journal a second copy of the pages',
        );
    }
}
