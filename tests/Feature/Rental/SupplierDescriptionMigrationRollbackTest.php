<?php

namespace Tests\Feature\Rental;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\RollsBackMigrationFiles;
use Tests\TestCase;

/**
 * P-687: `down()` drops `catalogue_products.supplier_description` and nothing else; `up()` puts it back
 * nullable and untouched by any default. No RefreshDatabase (DDL commits implicitly in MariaDB).
 */
class SupplierDescriptionMigrationRollbackTest extends TestCase
{
    use RollsBackMigrationFiles;

    private const MIGRATIONS = ['2026_12_18_000002_add_supplier_description_to_catalogue_products'];

    protected function tearDown(): void
    {
        Artisan::call('migrate');

        parent::tearDown();
    }

    public function test_rollback_drops_only_the_column_and_migrate_brings_it_back_nullable(): void
    {
        Artisan::call('migrate');
        $columns = Schema::getColumnListing('catalogue_products');
        $this->assertContains('supplier_description', $columns);

        $this->rollBackMigrationFiles(self::MIGRATIONS);

        $this->assertSame(array_values(array_diff($columns, ['supplier_description'])), Schema::getColumnListing('catalogue_products'));

        $this->assertSame(0, Artisan::call('migrate'), Artisan::output());

        $this->assertSame($columns, Schema::getColumnListing('catalogue_products'));
        $column = collect(Schema::getColumns('catalogue_products'))->firstWhere('name', 'supplier_description');
        $this->assertSame('text', $column['type_name']);
        $this->assertTrue($column['nullable']);
        $this->assertContains($column['default'], [null, 'NULL'], 'no default of its own (MariaDB spells a missing one NULL)');
    }
}
