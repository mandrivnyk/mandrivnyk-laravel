<?php

namespace Tests\Feature\Rental;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RollsBackMigrationFiles;
use Tests\TestCase;

/**
 * P-112: proves `2026_10_04_000020_widen_category_translation_seo_description`
 * both ways against the real test database, via information_schema. No
 * `RefreshDatabase`: DDL commits implicitly in MariaDB (same as the sibling
 * rollback tests). Leaves the schema fully migrated.
 */
class CategorySeoDescriptionWidenMigrationRollbackTest extends TestCase
{
    use RollsBackMigrationFiles;

    private const MIGRATIONS = ['2026_10_04_000020_widen_category_translation_seo_description'];

    protected function tearDown(): void
    {
        Artisan::call('migrate');

        parent::tearDown();
    }

    /** @return array{0: string, 1: string} */
    private function column(): array
    {
        $row = DB::selectOne(
            'select DATA_TYPE, IS_NULLABLE from information_schema.COLUMNS '.
            'where TABLE_SCHEMA = DATABASE() and TABLE_NAME = ? and COLUMN_NAME = ?',
            ['catalogue_category_translations', 'seo_description']
        );

        return [$row->DATA_TYPE, $row->IS_NULLABLE];
    }

    public function test_rolling_back_and_remigrating_widens_and_narrows_the_column(): void
    {
        Artisan::call('migrate');
        $this->assertSame(['text', 'YES'], $this->column());

        $this->rollBackMigrationFiles(self::MIGRATIONS);
        $this->assertSame(['varchar', 'YES'], $this->column());

        $this->assertSame(0, Artisan::call('migrate'), Artisan::output());
        $this->assertSame(['text', 'YES'], $this->column());
    }
}
