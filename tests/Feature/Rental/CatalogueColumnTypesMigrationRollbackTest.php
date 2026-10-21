<?php

namespace Tests\Feature\Rental;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

/**
 * P-409: `down()` of 2026_09_23_000002_fix_rental_catalogue_column_types narrows `summary` (text to
 * varchar(255)) and makes `rental_category_id` and `article` mandatory again. MariaDB refuses that over
 * offending rows only in strict mode; in a non-strict one it exits 0 and cuts or invents values (see the
 * docblock of the migration for the numbers). So `down()` refuses itself, and this test is its guard.
 *
 * The tables the migration names (`rental_products`, `rental_product_translations`) were renamed long ago
 * by 2026_09_24_000004, so they do not exist in the migrated schema. The test builds them in the shape they
 * had before `up()`, runs the real `up()` and then the real `down()`, and drops them again. It does not
 * touch any real table and so, unlike a chain rollback, does not depend on the later migrations. No
 * `RefreshDatabase`: the DDL commits implicitly in MariaDB.
 *
 * The chain itself was rolled back once by hand on a throw-away database on 2026-10-21 (every `down()` up
 * to this file passes; this file is the first to refuse) — that run is not repeated here.
 */
class CatalogueColumnTypesMigrationRollbackTest extends TestCase
{
    private const FILE = '2026_09_23_000002_fix_rental_catalogue_column_types';

    private ?string $sqlMode = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dropTables();
        DB::statement('create table rental_products (id bigint unsigned primary key auto_increment, '
            .'slug varchar(255) not null, rental_category_id bigint unsigned not null, article varchar(255) not null)');
        DB::statement('create table rental_product_translations (id bigint unsigned primary key auto_increment, '
            .'rental_product_id bigint unsigned not null, summary varchar(255) null)');

        $this->migration()->up();
    }

    protected function tearDown(): void
    {
        try {
            if ($this->sqlMode !== null) {
                DB::statement('set session sql_mode = ?', [$this->sqlMode]);
            }
            $this->dropTables();
        } finally {
            parent::tearDown();
        }
    }

    public function test_it_refuses_summaries_longer_than_255_and_changes_nothing(): void
    {
        $this->seedProduct('a', 5, 'A-1', str_repeat('я', 640));
        $this->seedProduct('b', 5, 'A-2', str_repeat('x', 255));

        $message = $this->refusal();

        $this->assertStringContainsString('1 row(s) of rental_product_translations have a summary longer than 255', $message);
        $this->assertStringContainsString('Nothing was changed', $message);
        $this->assertUntouched(640);
    }

    public function test_it_refuses_a_product_without_category_and_changes_nothing(): void
    {
        $this->seedProduct('a', null, 'A-1', 'short');

        $message = $this->refusal();

        $this->assertStringContainsString('1 row(s) of rental_products have no rental_category_id', $message);
        $this->assertUntouched(5);
        $this->assertNull(DB::table('rental_products')->value('rental_category_id'), 'NULL must not become 0');
    }

    public function test_it_refuses_the_same_way_when_mariadb_would_not(): void
    {
        // Without strict mode MariaDB would cut the summary to 255 characters and turn the NULL category
        // into 0 and exit 0. This is the case the guard exists for.
        $this->sqlMode = DB::selectOne('select @@sql_mode m')->m;
        DB::statement("set session sql_mode = 'NO_ENGINE_SUBSTITUTION'");

        $this->seedProduct('a', null, 'A-1', str_repeat('я', 640));

        $message = $this->refusal();

        $this->assertStringContainsString('Nothing was changed', $message);
        $this->assertUntouched(640);
        $this->assertNull(DB::table('rental_products')->value('rental_category_id'));
    }

    public function test_clean_rows_roll_back_and_a_null_article_becomes_empty(): void
    {
        $this->seedProduct('a', 5, null, str_repeat('я', 255));
        $this->seedProduct('b', 6, 'A-2', null);

        $this->migration()->down();

        $columns = collect(Schema::getColumns('rental_products'))->keyBy('name');
        $this->assertFalse($columns['rental_category_id']['nullable']);
        $this->assertFalse($columns['article']['nullable']);
        $this->assertSame('varchar(255)', $columns['article']['type']);
        $this->assertSame('varchar(255)', collect(Schema::getColumns('rental_product_translations'))->keyBy('name')['summary']['type']);

        $this->assertSame(['', 'A-2'], DB::table('rental_products')->orderBy('id')->pluck('article')->all());
        $this->assertSame([5, 6], DB::table('rental_products')->orderBy('id')->pluck('rental_category_id')->map(fn ($v) => (int) $v)->all());
        $this->assertSame(255, (int) DB::table('rental_product_translations')->min(DB::raw('char_length(summary)')));
        $this->assertNull(DB::table('rental_product_translations')->orderByDesc('id')->value('summary'));
    }

    private function refusal(): string
    {
        try {
            $this->migration()->down();
        } catch (RuntimeException $e) {
            return $e->getMessage();
        }

        $this->fail('down() went through over rows it cannot narrow');
    }

    private function assertUntouched(int $longestSummary): void
    {
        $columns = collect(Schema::getColumns('rental_products'))->keyBy('name');
        $this->assertTrue($columns['rental_category_id']['nullable'], 'the schema must stay as up() left it');
        $this->assertTrue($columns['article']['nullable']);
        $this->assertSame('text', collect(Schema::getColumns('rental_product_translations'))->keyBy('name')['summary']['type']);
        $this->assertSame($longestSummary, (int) DB::table('rental_product_translations')->max(DB::raw('char_length(summary)')), 'no summary may be cut');
        $this->assertSame(0, DB::table('rental_products')->where('article', '')->count(), 'no article may be rewritten');
    }

    private function seedProduct(string $slug, ?int $category, ?string $article, ?string $summary): void
    {
        $id = DB::table('rental_products')->insertGetId(['slug' => $slug, 'rental_category_id' => $category, 'article' => $article]);
        DB::table('rental_product_translations')->insert(['rental_product_id' => $id, 'summary' => $summary]);
    }

    private function migration(): Migration
    {
        return require database_path('migrations/'.self::FILE.'.php');
    }

    private function dropTables(): void
    {
        Schema::dropIfExists('rental_product_translations');
        Schema::dropIfExists('rental_products');
    }
}
