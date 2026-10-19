<?php

namespace Tests\Feature\Delivery;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\RollsBackMigrationFiles;
use Tests\TestCase;

/**
 * P-368: the migration that gives an order the carrier's two keys goes back and forth on the test database, and `down()` removes
 * exactly the two columns. Not `RefreshDatabase`: DDL commits implicitly.
 */
class NovaPoshtaOrderKeysMigrationRollbackTest extends TestCase
{
    use RollsBackMigrationFiles;

    protected function tearDown(): void
    {
        Artisan::call('migrate');

        parent::tearDown();
    }

    public function test_the_keys_migration_goes_back_alone_and_takes_only_its_own_columns(): void
    {
        $before = collect(Schema::getColumns('orders'))->pluck('name')->all();
        $this->assertContains('delivery_city_ref', $before);

        $this->rollBackMigrationFiles(['2026_10_19_000001_add_directory_keys_to_orders_delivery']);

        $after = collect(Schema::getColumns('orders'))->pluck('name')->all();
        $this->assertSame(['delivery_city_ref', 'delivery_branch_ref'], array_values(array_diff($before, $after)));
        $this->assertContains('delivery_city', $after);
        $this->assertContains('delivery_branch_name', $after);

        $this->assertSame(0, Artisan::call('migrate'), Artisan::output());
        $columns = collect(Schema::getColumns('orders'))->keyBy('name');
        foreach (['delivery_city_ref', 'delivery_branch_ref'] as $name) {
            $this->assertTrue($columns[$name]['nullable'], $name);
            $this->assertStringContainsString('(36)', $columns[$name]['type'], $name);
        }
    }
}
