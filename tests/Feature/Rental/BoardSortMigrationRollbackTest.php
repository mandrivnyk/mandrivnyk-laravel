<?php

namespace Tests\Feature\Rental;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\Concerns\RollsBackMigrationFiles;
use Tests\TestCase;

/**
 * P-111: `down()` by file name through `--path` (`RollsBackMigrationFiles`), not `--step`. The list is the one
 * file: no later migration touches `catalogue_products.board_sort`. No `RefreshDatabase` (DDL commits
 * implicitly in MariaDB): rows made here are removed in tearDown.
 */
class BoardSortMigrationRollbackTest extends TestCase
{
    use RollsBackMigrationFiles;

    private const MIGRATIONS = ['2026_10_04_000019_add_board_sort_to_catalogue_products'];

    protected function tearDown(): void
    {
        DB::table('catalogue_products')->where('slug', 'like', 'p111-%')->delete();
        Artisan::call('migrate');

        parent::tearDown();
    }

    private function insert(string $slug, array $extra = []): void
    {
        DB::table('catalogue_products')->insert(['slug' => $slug, 'servicing_days' => 1, 'created_at' => now(), 'updated_at' => now()] + $extra);
    }

    public function test_rolling_back_removes_the_column_and_migrating_again_restores_it_empty(): void
    {
        Artisan::call('migrate');
        $col = collect(Schema::getColumns('catalogue_products'))->firstWhere('name', 'board_sort');
        $this->assertNotNull($col);
        $this->assertTrue($col['nullable']);
        $this->assertContains($col['default'], [null, 'NULL'], 'no default: empty means not placed');
        $this->insert('p111-a');

        $this->rollBackMigrationFiles(self::MIGRATIONS);
        $this->assertFalse(Schema::hasColumn('catalogue_products', 'board_sort'));
        $this->assertTrue(Schema::hasColumn('catalogue_products', 'short_name'), 'the predecessor is intact');

        $this->assertSame(0, Artisan::call('migrate'), Artisan::output());
        $this->assertTrue(Schema::hasColumn('catalogue_products', 'board_sort'));
        $this->assertSame(0, DB::table('catalogue_products')->whereNotNull('board_sort')->count(), 'migrating fills nothing');
    }

    public function test_rollback_refuses_while_a_placed_model_would_lose_its_place(): void
    {
        Artisan::call('migrate');
        $this->insert('p111-b', ['board_sort' => 3]);

        try {
            $this->rollBackMigrationFiles(self::MIGRATIONS);
            $this->fail('rollback must refuse with a placed model present');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('1 products', $e->getMessage());
        }

        $this->assertTrue(Schema::hasColumn('catalogue_products', 'board_sort'), 'schema untouched by the refused rollback');
        $this->assertSame(3, (int) DB::table('catalogue_products')->where('slug', 'p111-b')->value('board_sort'));
    }
}
