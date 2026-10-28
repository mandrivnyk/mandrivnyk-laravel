<?php

namespace Tests\Feature\Docs;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RollsBackMigrationFiles;
use Tests\Concerns\SeededRows;
use Tests\TestCase;

/**
 * P-500: the checker that the migration-rollback tests use at their end ({@see RollsBackMigrationFiles})
 * to say "the seeded rows are not the ones the schema dump carries". It has to be shown to see a difference, or a
 * green rollback test says nothing about the rows - and it has to be shown to be quiet on a database that is
 * right, or every rollback test fails for a reason that is not theirs.
 *
 * Everything here happens inside `RefreshDatabase`'s transaction and is rolled back. What this class CANNOT do
 * is catch a leak made by another test: it looks at the database of its own worker at the moment it runs, and
 * which tests have run there before is the very thing P-500 is about (it depends on how the tests are dealt out).
 * The place where a leak is caught is the end of each rollback test, in the trait.
 */
class SeededRowsTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_database_built_from_the_dump_has_no_difference(): void
    {
        $this->assertSame([], SeededRows::differences());
    }

    public function test_a_changed_value_is_named_with_its_table(): void
    {
        DB::table('rental_shop_settings')->update(['deposit_document_percent' => 35]);

        $differences = SeededRows::differences();

        $this->assertCount(2, $differences, 'the row as it should be is missing, and the row as it is stands in its place');
        $this->assertStringStartsWith('rental_shop_settings:', $differences[0]);
        $this->assertStringContainsString('"deposit_document_percent":35', implode("\n", $differences));
        $this->assertStringContainsString('"deposit_document_percent":50', implode("\n", $differences));
    }

    public function test_a_missing_and_an_extra_row_are_both_seen(): void
    {
        DB::table('roles')->where('code', 'catalogue_only')->delete();
        DB::table('order_status_labels')->insert(['code' => 'p500-extra', 'name_uk' => 'x', 'name_ru' => 'x', 'color' => 'gray', 'sort_order' => 99]);

        $text = implode("\n", SeededRows::differences());

        $this->assertStringContainsString('roles: the dump seeds this row and the database does not hold it', $text);
        $this->assertStringContainsString('order_status_labels: the database holds this row and the dump does not seed it', $text);
        $this->assertStringContainsString('p500-extra', $text);
    }

    public function test_the_timestamps_do_not_count(): void
    {
        DB::table('rental_shop_settings')->update(['updated_at' => '2001-01-01 00:00:00']);
        DB::table('board_marks')->update(['created_at' => '2001-01-01 00:00:00']);

        $this->assertSame([], SeededRows::differences(), 'a table a migration re-creates is seeded again with the time of that run');
    }

    public function test_every_seeded_table_is_looked_at(): void
    {
        // the list is the one tools/schema-dump.sh dumps; a table added there and not here would go unwatched
        $script = (string) file_get_contents(base_path('tools/schema-dump.sh'));
        preg_match('/^SEEDED="([^"]+)"/m', $script, $m);

        $this->assertSame(
            collect(explode(' ', $m[1]))->sort()->values()->all(),
            collect(SeededRows::TABLES)->sort()->values()->all(),
        );
    }
}
