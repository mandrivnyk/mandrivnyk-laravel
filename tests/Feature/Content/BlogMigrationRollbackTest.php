<?php

namespace Tests\Feature\Content;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\RollsBackMigrationFiles;
use Tests\TestCase;

/**
 * P-313: the blog migration goes backwards and forwards on the test database and `down()`
 * removes exactly what `up()` added. Not `RefreshDatabase`: DDL commits implicitly.
 */
class BlogMigrationRollbackTest extends TestCase
{
    use RollsBackMigrationFiles;

    // P-328: the params table has a foreign key to `blog_posts`, so its migration goes back with the blog's.
    // P-631 added the picture of a post; it is part of the blog's schema and rolls back with it.
    // P-638 added `ours_since`, the mark that a person has edited the post, and the same holds for it.
    private const MIGRATIONS = [
        '2026_10_17_000010_create_blog_tables',
        '2026_10_17_000011_create_blog_post_params_table',
        '2026_11_05_000001_add_featured_image_to_blog_posts',
        '2026_11_08_000001_add_ours_since_to_blog_posts',
    ];

    private const TABLES = ['blogs', 'blog_posts', 'blog_comments', 'blog_post_params'];

    protected function tearDown(): void
    {
        Artisan::call('migrate');

        parent::tearDown();
    }

    public function test_rolling_back_and_remigrating_reproduces_the_schema(): void
    {
        Artisan::call('migrate');
        $others = array_values(array_diff(collect(Schema::getTables(DB::connection()->getDatabaseName()))->pluck('name')->all(), self::TABLES));
        foreach (self::TABLES as $table) {
            $this->assertTrue(Schema::hasTable($table));
        }

        $this->rollBackMigrationFiles(self::MIGRATIONS);

        foreach (self::TABLES as $table) {
            $this->assertFalse(Schema::hasTable($table));
        }
        $after = collect(Schema::getTables(DB::connection()->getDatabaseName()))->pluck('name')->all();
        sort($others);
        sort($after);
        $this->assertSame($others, $after, 'down() removes exactly the tables up() added');

        $this->assertSame(0, Artisan::call('migrate'), Artisan::output());

        $unique = fn (string $t) => collect(Schema::getIndexes($t))->filter(fn ($i) => $i['unique'])->pluck('columns')->all();
        $this->assertContains(['legacy_id'], $unique('blogs'));
        $this->assertContains(['slug'], $unique('blogs'));
        $this->assertContains(['legacy_id'], $unique('blog_posts'));
        $this->assertContains(['blog_id', 'slug'], $unique('blog_posts'));
        $this->assertContains(['legacy_id'], $unique('blog_comments'));
        $this->assertContains(['blog_post_id', 'name'], $unique('blog_post_params'));
        $this->assertTrue(Schema::hasColumn('blogs', 'locale'));
        $this->assertFalse(Schema::hasColumn('blog_posts', 'locale'), 'the language belongs to the blog');
        $this->assertSame(5, (int) DB::selectOne("select character_maximum_length l from information_schema.columns where table_schema = database() and table_name = 'blogs' and column_name = 'locale'")->l);
    }
}
