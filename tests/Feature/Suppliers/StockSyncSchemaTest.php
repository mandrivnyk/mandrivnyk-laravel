<?php

namespace Tests\Feature\Suppliers;

use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Suppliers\Enums\StockSyncAuth;
use App\Modules\Suppliers\Enums\StockSyncItemStatus;
use App\Modules\Suppliers\Enums\StockSyncRunMode;
use App\Modules\Suppliers\Enums\StockSyncSource;
use App\Modules\Suppliers\Models\StockSyncItem;
use App\Modules\Suppliers\Models\StockSyncRun;
use App\Modules\Suppliers\Models\StockSyncSupplier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * P-485: the three tables of the stock sync, carried over from the legacy plugin's own schema. What is held
 * here is that they exist with the fields the legacy has, that the closed sets are closed, and that the
 * supplier's password is not lying in the database as text - it is a live credential of a third party.
 *
 * Nothing in this card reads a file or writes to the catalogue; the last test says so with numbers.
 */
class StockSyncSchemaTest extends TestCase
{
    use RefreshDatabase;

    private function supplier(array $extra = []): StockSyncSupplier
    {
        return StockSyncSupplier::create([
            'code' => $extra['code'] ?? 'gorgany',
            'name' => 'Gorgany',
            'source_type' => StockSyncSource::Url,
            'source_url' => 'https://example.test/stock.xlsx',
            'auth_type' => StockSyncAuth::Basic,
            'auth_login' => 'reader',
            'auth_password' => 'a-secret-nobody-prints',
            'column_map' => ['barcode' => 0, 'price' => 3],
            'brands' => ['Gorgany'],
            'variant_rules' => ['short_side' => 'never'],
        ] + $extra);
    }

    public function test_the_three_tables_are_there_with_the_fields_the_legacy_keeps(): void
    {
        foreach ([
            'stock_sync_suppliers' => ['code', 'name', 'is_enabled', 'sort', 'source_type', 'source_path', 'source_url', 'media_url',
                'auth_type', 'auth_login', 'auth_password', 'auth_url', 'auth_extra', 'sheet_index', 'skip_rows', 'column_map',
                'brands', 'variant_rules', 'price_multiplier', 'price_round', 'default_quantity', 'update_price', 'update_stock',
                'zero_missing', 'used_update', 'used_multiplier', 'used_round'],
            'stock_sync_runs' => ['stock_sync_supplier_id', 'mode', 'source_type', 'file_name', 'status', 'rows_total', 'rows_valid',
                'rows_matched', 'rows_unmatched', 'rows_ambiguous', 'skus_stock', 'skus_price', 'skus_used', 'skus_zeroed',
                'user_id', 'error', 'started_at', 'finished_at'],
            'stock_sync_items' => ['stock_sync_run_id', 'stock_sync_supplier_id', 'row_number', 'match_key', 'barcode', 'vendor_code',
                'name', 'brand', 'color', 'size', 'price', 'price_opt', 'quantity', 'catalogue_product_id',
                'catalogue_product_variant_id', 'used_variant_id', 'used_price', 'status', 'message'],
        ] as $table => $columns) {
            $this->assertTrue(Schema::hasTable($table), $table);
            foreach ($columns as $column) {
                $this->assertTrue(Schema::hasColumn($table, $column), "{$table}.{$column}");
            }
        }

        // The one field of the legacy profile we did NOT carry over: it points at one of several warehouses,
        // and we keep one stock per variant (P-483), so it would mean nothing here.
        $this->assertFalse(Schema::hasColumn('stock_sync_suppliers', 'stock_id'), 'stock_id is gone on purpose');
    }

    public function test_a_run_and_its_rows_hang_on_the_profile_and_go_with_it(): void
    {
        $supplier = $this->supplier();
        $run = StockSyncRun::create([
            'stock_sync_supplier_id' => $supplier->id,
            'mode' => StockSyncRunMode::Preview,
            'source_type' => StockSyncSource::Url,
            'started_at' => now(),
        ]);
        $item = StockSyncItem::create([
            'stock_sync_run_id' => $run->id,
            'stock_sync_supplier_id' => $supplier->id,
            'row_number' => 7,
            'match_key' => '4820152610003',
            'status' => StockSyncItemStatus::Unmatched,
        ]);

        $this->assertSame($supplier->id, $run->supplier->id);
        $this->assertSame($run->id, $item->run->id);
        $this->assertSame(1, $supplier->runs()->count());
        $this->assertNull($item->variant, 'nothing matched yet, and that is a NULL, not a product id of zero');

        $supplier->delete();
        $this->assertSame(0, StockSyncRun::count(), 'a run without its profile is wreckage, not data');
        $this->assertSame(0, StockSyncItem::count());
    }

    public function test_the_closed_sets_are_closed(): void
    {
        $supplier = $this->supplier();

        $this->assertInstanceOf(StockSyncSource::class, $supplier->fresh()->source_type);
        $this->assertSame('url', $supplier->fresh()->source_type->value);

        foreach ([
            ['source_type', 'ftp'],
            ['auth_type', 'oauth'],
        ] as [$column, $wrong]) {
            try {
                $supplier->update([$column => $wrong]);
                $this->fail("{$column} took [{$wrong}], which is not one of its values");
            } catch (\ValueError $e) {
                $this->assertStringContainsString($wrong, $e->getMessage());
            }
        }

        $run = StockSyncRun::create(['stock_sync_supplier_id' => $supplier->id, 'mode' => StockSyncRunMode::Import, 'started_at' => now()]);
        $this->assertSame('import', $run->fresh()->mode->value);
        $this->expectException(\ValueError::class);
        $run->update(['mode' => 'dry-run']);
    }

    public function test_the_suppliers_password_is_not_in_the_database_as_text(): void
    {
        $supplier = $this->supplier();

        $stored = (string) DB::table('stock_sync_suppliers')->where('id', $supplier->id)->value('auth_password');
        $this->assertNotSame('a-secret-nobody-prints', $stored, 'the column holds ciphertext, not the password');
        $this->assertStringNotContainsString('a-secret-nobody-prints', $stored);
        $this->assertSame('a-secret-nobody-prints', $supplier->fresh()->auth_password, 'and the application still reads it');

        // It cannot leave the model by accident either: not in an array, not in JSON, not in a log line.
        $this->assertArrayNotHasKey('auth_password', $supplier->fresh()->toArray());
        $this->assertStringNotContainsString('a-secret-nobody-prints', $supplier->fresh()->toJson());
    }

    public function test_the_catalogue_is_untouched_by_all_of_this(): void
    {
        $products = CatalogueProduct::count();
        $variants = CatalogueProductVariant::count();

        $supplier = $this->supplier();
        $run = StockSyncRun::create(['stock_sync_supplier_id' => $supplier->id, 'mode' => StockSyncRunMode::Import, 'started_at' => now()]);
        StockSyncItem::create(['stock_sync_run_id' => $run->id, 'stock_sync_supplier_id' => $supplier->id, 'match_key' => 'x']);

        $this->assertSame($products, CatalogueProduct::count(), 'this card writes nothing to the catalogue');
        $this->assertSame($variants, CatalogueProductVariant::count());
    }
}
