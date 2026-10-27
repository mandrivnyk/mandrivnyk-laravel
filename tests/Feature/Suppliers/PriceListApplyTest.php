<?php

namespace Tests\Feature\Suppliers;

use App\Modules\Rental\Enums\AttributeStatus;
use App\Modules\Rental\Enums\AttributeValueType;
use App\Modules\Rental\Models\CatalogueAttribute;
use App\Modules\Rental\Models\CatalogueAttributeValue;
use App\Modules\Rental\Models\CatalogueAttributeValueOption;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Suppliers\Enums\StockSyncRunMode;
use App\Modules\Suppliers\Enums\StockSyncRunStatus;
use App\Modules\Suppliers\Models\StockSyncRun;
use App\Modules\Suppliers\Models\StockSyncSupplier;
use App\Modules\Suppliers\PriceList\Source\FetchedFile;
use App\Modules\Suppliers\Sync\AppliedStock;
use App\Modules\Suppliers\Sync\ApplyRun;
use App\Modules\Suppliers\Sync\PreviewRun;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\Concerns\HoldsTheSuppliersStock;
use Tests\TestCase;
use ZipArchive;

/**
 * P-490, docs/tasks/P-490-applying-the-sync-to-the-catalogue.md. The one card that writes. Every
 * requirement of it is a number here: the difference between the dry run and the application is zero,
 * no used stock moved, no product was created, no name changed, and an interrupted run leaves the
 * catalogue exactly as it was while the run row says it failed.
 */
class PriceListApplyTest extends TestCase
{
    use CreatesStorefrontRecords;
    use HoldsTheSuppliersStock;
    use RefreshDatabase;

    /** @var list<string> */
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }
        parent::tearDown();
    }

    /** @param  list<array<int, string|int|float>>  $rows */
    private function priceList(array $rows): FetchedFile
    {
        $sheet = '<?xml version="1.0"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>';
        foreach ($rows as $index => $row) {
            $sheet .= '<row r="'.($index + 1).'">';
            foreach ($row as $column => $value) {
                $reference = chr(65 + $column).($index + 1);
                $sheet .= is_string($value)
                    ? '<c r="'.$reference.'" t="inlineStr"><is><t>'.htmlspecialchars($value, ENT_QUOTES, 'UTF-8').'</t></is></c>'
                    : '<c r="'.$reference.'"><v>'.$value.'</v></c>';
            }
            $sheet .= '</row>';
        }
        $sheet .= '</sheetData></worksheet>';

        $path = tempnam(sys_get_temp_dir(), 'p490').'.xlsx';
        $this->files[] = $path;
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Прайс" sheetId="1" r:id="rId1"/></sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/></Relationships>');
        $zip->addFromString('xl/worksheets/sheet1.xml', $sheet);
        $zip->close();

        return new FetchedFile($path, 'prices.xlsx');
    }

    /** @param  array<string, mixed>  $fields */
    private function supplier(array $fields = []): StockSyncSupplier
    {
        return StockSyncSupplier::create(array_merge([
            'code' => 'terra',
            'name' => 'Terra Incognita',
            'source_type' => 'folder',
            'skip_rows' => 1,
            'column_map' => ['match' => 'barcode', 'match_target' => 'scanbarcode', 'barcode' => 0, 'name' => 1, 'price' => 2, 'quantity' => 3, 'quantity_mode' => 'number'],
            'brands' => ['Terra Incognita'],
            'zero_missing' => false,
        ], $fields));
    }

    private function variant(CatalogueProduct $product, ?string $barcode, ?int $stock, ?float $price, string $condition = 'new', bool $own = false): CatalogueProductVariant
    {
        $variant = CatalogueProductVariant::create([
            'catalogue_product_id' => $product->id,
            'condition' => $condition,
            'barcode' => $barcode,
            'price' => $price,
            'stock' => $stock,
            'is_available' => true,
            'sort' => 0,
        ]);
        // P-526: «the variant holds N» in these fixtures meant «the supplier's N»; the shop's own part is `own: true`.
        if ($stock !== null && $condition === 'new' && ! $own) {
            $this->supplierRow($variant, $stock);
        }

        return $variant;
    }

    private function brandOf(CatalogueProduct $product, string $brand): void
    {
        $attribute = CatalogueAttribute::firstOrCreate(
            ['code' => 'brand'],
            ['value_type' => AttributeValueType::Varchar, 'is_selectable' => true, 'is_multiple' => false, 'status' => AttributeStatus::Public, 'sort' => 0],
        );
        $option = CatalogueAttributeValueOption::firstOrCreate(['catalogue_attribute_id' => $attribute->id, 'value' => $brand], ['sort' => 0]);
        CatalogueAttributeValue::create([
            'catalogue_product_id' => $product->id,
            'catalogue_attribute_id' => $attribute->id,
            'catalogue_attribute_value_option_id' => $option->id,
            'sort' => 0,
        ]);
    }

    public function test_the_stock_and_the_price_become_the_suppliers_and_nothing_else_moves(): void
    {
        $tent = $this->product('tent');
        $new = $this->variant($tent, '4743131038288', stock: 3, price: 1200);
        $used = $this->variant($tent, null, stock: null, price: 900, condition: 'used');
        $untouched = $this->variant($this->product('other'), '4743131000009', stock: 4, price: 500);

        $products = CatalogueProduct::count();
        $names = DB::table('catalogue_product_translations')->orderBy('id')->pluck('name')->all();

        $file = $this->priceList([
            ['Штрихкод', 'Назва', 'Ціна', 'Залишок'],
            ['4743131038288', 'Намет Terra', 1500, 7],
        ]);
        $result = ApplyRun::of($this->supplier(), $file);

        $this->assertTrue($result->ok, $result->error);
        $this->assertSame(['stock' => 0, 'price' => 0, 'used' => 0, 'zeroed' => 0], $result->drift(), 'the application and the dry run do not differ');
        $this->assertSame(['stock' => 1, 'price' => 1, 'used' => 1, 'zeroed' => 0], $result->written);

        $this->assertSame(7, $new->fresh()->stock, 'the stock is the supplier s');
        $this->assertSame('1500.00', $new->fresh()->price);
        $this->assertSame('1100.00', $used->fresh()->price, 'the used price is derived: 1500 -> 1050 -> 1100');
        $this->assertNull($used->fresh()->stock, 'and its stock is NOT touched: a used thing is one thing, and it is ours (P-447)');
        $this->assertSame([4, '500.00'], [$untouched->fresh()->stock, $untouched->fresh()->price], 'a variant the file never mentioned is left alone');

        $this->assertSame($products, CatalogueProduct::count(), 'no product was created: an unmatched row goes into the report');
        $this->assertSame($names, DB::table('catalogue_product_translations')->orderBy('id')->pluck('name')->all(), 'and no name changed');

        $run = StockSyncRun::find($result->runId);
        $this->assertSame(StockSyncRunMode::Import, $run->mode);
        $this->assertSame(StockSyncRunStatus::Done, $run->status);
        $this->assertNotNull($run->finished_at);
    }

    public function test_a_used_variant_gets_its_price_and_never_its_stock_even_in_numbers(): void
    {
        $tent = $this->product('tent');
        $this->variant($tent, '4743131038288', stock: 1, price: 1000);
        $usedOne = $this->variant($tent, null, stock: 5, price: 100, condition: 'used');
        $usedTwo = $this->variant($tent, null, stock: null, price: 200, condition: 'used');

        $file = $this->priceList([['Штрихкод', 'Назва', 'Ціна', 'Залишок'], ['4743131038288', 'Намет', 1500, 2]]);
        $result = ApplyRun::of($this->supplier(), $file);

        $this->assertSame(2, $result->written['used'], 'both twins of that product got the derived price');
        $this->assertSame(['1100.00', '1100.00'], [$usedOne->fresh()->price, $usedTwo->fresh()->price]);
        $this->assertSame([5, null], [$usedOne->fresh()->stock, $usedTwo->fresh()->stock], 'used stocks changed: 0');
    }

    public function test_what_vanished_from_the_price_list_is_zeroed_and_counted(): void
    {
        $ours = $this->product('terra-tent');
        $this->brandOf($ours, 'Terra Incognita (Україна)');
        $supplied = $this->variant($ours, '4743131038288', stock: 1, price: 100);
        $vanished = $this->variant($ours, '4743131000001', stock: 9, price: 200);
        $stranger = $this->product('elan');
        $this->brandOf($stranger, 'Elan');
        $strangersStock = $this->variant($stranger, '4743131000004', stock: 8, price: 300);

        $file = $this->priceList([['Штрихкод', 'Назва', 'Ціна', 'Залишок'], ['4743131038288', 'Намет', 100, 4]]);
        $result = ApplyRun::of($this->supplier(['zero_missing' => true]), $file);

        $this->assertSame(1, $result->written['zeroed']);
        $this->assertSame(0, $result->drift()['zeroed']);
        $this->assertSame(0, $vanished->fresh()->stock, 'no row in the file means none in the shop');
        $this->assertSame(4, $supplied->fresh()->stock);
        $this->assertSame(8, $strangersStock->fresh()->stock, "another brand's shelf is never emptied by this supplier");
        $this->assertSame(1, StockSyncRun::find($result->runId)->skus_zeroed);
    }

    /**
     * Proved by breaking it: the second row carries a price no `decimal(15,4)` column can hold, so the
     * write fails half way through. The catalogue must be exactly as it was - that is what the one
     * transaction is for - and the run row must still be there, saying `failed`, which is why that row
     * is written OUTSIDE the transaction.
     */
    public function test_an_interrupted_run_leaves_no_half_change_and_says_where_it_stopped(): void
    {
        $first = $this->variant($this->product('a'), '4743131038288', stock: 1, price: 100);
        $second = $this->variant($this->product('b'), '4743131038289', stock: 2, price: 200);
        $before = DB::table('catalogue_product_variants')->orderBy('id')->get(['id', 'stock', 'price'])->map(fn ($row) => (array) $row)->all();

        $file = $this->priceList([
            ['Штрихкод', 'Назва', 'Ціна', 'Залишок'],
            ['4743131038288', 'Перший', 150, 5],
            ['4743131038289', 'Другий', 999999999999999999, 6],
        ]);
        $result = ApplyRun::of($this->supplier(), $file);

        $this->assertFalse($result->ok, 'the run did break');
        $this->assertNotSame('', $result->error);
        // Both rows were planned, so the first one WAS written before the second broke - that is what
        // makes the unchanged catalogue below a rollback rather than a run that never started.
        $this->assertSame(2, $result->plan->counters['skus_stock']);
        $this->assertSame($before, DB::table('catalogue_product_variants')->orderBy('id')->get(['id', 'stock', 'price'])->map(fn ($row) => (array) $row)->all(),
            'the first row was written and rolled back with the second: no half-change');
        $this->assertSame([1, 2], [$first->fresh()->stock, $second->fresh()->stock]);

        $run = StockSyncRun::find($result->runId);
        $this->assertSame(StockSyncRunStatus::Failed, $run->status, 'and the journal survived to say so');
        $this->assertNotSame('', (string) $run->error);
        $this->assertNotNull($run->finished_at);
    }

    public function test_a_switch_that_is_off_writes_nothing_of_its_own(): void
    {
        $tent = $this->product('tent');
        $new = $this->variant($tent, '4743131038288', stock: 3, price: 1200);
        $used = $this->variant($tent, null, stock: null, price: 900, condition: 'used');

        $file = $this->priceList([['Штрихкод', 'Назва', 'Ціна', 'Залишок'], ['4743131038288', 'Намет', 1500, 7]]);
        $result = ApplyRun::of($this->supplier(['update_price' => false, 'used_update' => false]), $file);

        $this->assertSame(['stock' => 1, 'price' => 0, 'used' => 0, 'zeroed' => 0], $result->written);
        $this->assertSame(7, $new->fresh()->stock);
        $this->assertSame('1200.00', $new->fresh()->price, 'update_price off: the price stands');
        $this->assertSame('900.00', $used->fresh()->price, 'used_update off: the used price stands');
    }

    public function test_the_command_asks_before_it_writes_and_says_which_database(): void
    {
        $tent = $this->product('tent');
        $new = $this->variant($tent, '4743131038288', stock: 3, price: 1200);
        $this->supplier();
        $file = $this->priceList([['Штрихкод', 'Назва', 'Ціна', 'Залишок'], ['4743131038288', 'Намет', 1500, 7]]);

        $this->artisan('suppliers:sync:apply', ['supplier' => 'terra', '--file' => $file->path])
            ->expectsOutputToContain('Ця команда ЗМІНИТЬ каталог у базі: '.DB::connection()->getDatabaseName())
            ->expectsConfirmation('Застосувати прайс «terra» до цієї бази?', 'no')
            ->assertFailed();
        $this->assertSame(3, $new->fresh()->stock, 'a no writes nothing');
        $this->assertSame(0, StockSyncRun::count());

        $this->artisan('suppliers:sync:apply', ['supplier' => 'terra', '--file' => $file->path, '--yes' => true])
            ->expectsOutputToContain('Записано рівно те, що показував пробний прогін.')
            ->assertSuccessful();
        $this->assertSame(7, $new->fresh()->stock);
    }

    public function test_the_preview_command_writes_nothing_and_the_apply_command_needs_a_profile(): void
    {
        $this->artisan('suppliers:sync:preview', ['supplier' => 'nobody'])->assertFailed();
        $this->artisan('suppliers:sync:apply', ['supplier' => 'nobody', '--yes' => true])->assertFailed();
        $this->assertSame(0, StockSyncRun::count());
    }

    /**
     * P-517. The trace: one row per touched variant, each with «було -> стало» for what changed, and the
     * zeroed one marked as such. The unmatched row of the file leaves none.
     */
    public function test_the_application_leaves_a_row_per_touched_variant_with_was_and_became(): void
    {
        $ours = $this->product('terra-tent');
        $this->brandOf($ours, 'Terra Incognita');
        $new = $this->variant($ours, '4743131038288', stock: 3, price: 1200);
        $used = $this->variant($ours, null, stock: null, price: 900, condition: 'used');
        $vanished = $this->variant($ours, '4743131000001', stock: 9, price: 200);

        $file = $this->priceList([
            ['Штрихкод', 'Назва', 'Ціна', 'Залишок'],
            ['4743131038288', 'Намет', 1500, 7],
            ['9999999999999', 'Чужа річ', 10, 1],
        ]);
        $result = ApplyRun::of($this->supplier(['zero_missing' => true]), $file);

        $items = DB::table('stock_sync_items')->where('stock_sync_run_id', $result->runId)->orderBy('id')->get();
        $this->assertCount(2, $items, 'the matched-and-changed row and the zeroed variant: the unmatched row of the file is a number, not a row');

        $matched = $items->firstWhere('catalogue_product_variant_id', $new->id);
        $this->assertSame([3, 7], [$matched->stock_from, $matched->stock_to]);
        $this->assertSame([1200.0, 1500.0], [(float) $matched->price_from, (float) $matched->price_to]);
        $this->assertSame($used->id, $matched->used_variant_id);
        $this->assertSame([900.0, 1100.0], [(float) $matched->used_price_from, (float) $matched->used_price_to]);
        $this->assertSame('matched', $matched->status);

        $zeroed = $items->firstWhere('catalogue_product_variant_id', $vanished->id);
        $this->assertSame('zeroed', $zeroed->status);
        $this->assertSame([9, 0], [$zeroed->stock_from, $zeroed->stock_to]);
        $this->assertNull($zeroed->price_to);
    }

    public function test_unmatched_rows_are_not_written_however_many_the_file_has(): void
    {
        $ours = $this->product('tent');
        $this->variant($ours, '4743131038288', stock: 3, price: 1200);
        $this->supplier();

        $few = [['Штрихкод', 'Назва', 'Ціна', 'Залишок'], ['4743131038288', 'Намет', 1500, 7]];
        for ($i = 0; $i < 10; $i++) {
            $few[] = ['700000000000'.$i, 'Чуже '.$i, 10, 1];
        }
        $many = $few;
        for ($i = 10; $i < 1000; $i++) {
            $many[] = ['70000000'.str_pad((string) $i, 5, '0', STR_PAD_LEFT), 'Чуже '.$i, 10, 1];
        }

        $first = ApplyRun::of(StockSyncSupplier::where('code', 'terra')->first(), $this->priceList($few));
        $afterFew = DB::table('stock_sync_items')->count();
        DB::table('catalogue_product_variants')->update(['stock' => 3, 'price' => 1200]);
        $second = ApplyRun::of(StockSyncSupplier::where('code', 'terra')->first(), $this->priceList($many));

        $this->assertSame(1, $afterFew);
        $this->assertSame(2, DB::table('stock_sync_items')->count(), 'a thousand foreign rows added exactly as many rows as ten: none');
        $this->assertSame(1000, $second->plan->counters['rows_unmatched']);
        $this->assertSame(1000, StockSyncRun::find($second->runId)->rows_unmatched, 'they are a number on the run');
    }

    /**
     * The plan promises a stock change, the database already holds the value: `update()` says zero rows,
     * and the report says zero - not one, as when the counter was the presence of a key in an array.
     */
    public function test_the_counter_says_zero_when_the_database_did_not_change(): void
    {
        $ours = $this->product('tent');
        $variant = $this->variant($ours, '4743131038288', stock: 3, price: 1200);
        $supplier = $this->supplier();
        $plan = PreviewRun::of($supplier, $this->priceList([['Штрихкод', 'Назва', 'Ціна', 'Залишок'], ['4743131038288', 'Намет', 1500, 7]]), save: false);
        $this->assertSame(1, $plan->counters['skus_stock'], 'the plan does promise a change');

        // Someone got there first: the stock and the price already are what the plan would write.
        $variant->update(['stock' => 7, 'price' => 1500]);
        $run = StockSyncRun::create(['stock_sync_supplier_id' => $supplier->id, 'mode' => StockSyncRunMode::Import, 'source_type' => 'folder', 'file_name' => 'x', 'status' => StockSyncRunStatus::Running, 'started_at' => now()]);

        $written = ApplyRun::write($plan, (int) $run->id, (int) $supplier->id);

        $this->assertSame(['stock' => 0, 'price' => 0, 'used' => 0, 'zeroed' => 0], $written);
        $this->assertSame(0, DB::table('stock_sync_items')->count(), 'and a variant nothing changed in leaves no row');
    }

    public function test_a_second_application_changes_nothing_and_says_so(): void
    {
        $ours = $this->product('tent');
        $this->brandOf($ours, 'Terra Incognita');
        $this->variant($ours, '4743131038288', stock: 3, price: 1200);
        $this->variant($ours, '4743131000001', stock: 9, price: 200);
        $supplier = $this->supplier(['zero_missing' => true]);
        $rows = [['Штрихкод', 'Назва', 'Ціна', 'Залишок'], ['4743131038288', 'Намет', 1500, 7]];

        $first = ApplyRun::of($supplier, $this->priceList($rows));
        $second = ApplyRun::of($supplier, $this->priceList($rows));

        $this->assertSame(['stock' => 1, 'price' => 1, 'used' => 0, 'zeroed' => 1], $first->written);
        $this->assertSame(['stock' => 0, 'price' => 0, 'used' => 0, 'zeroed' => 0], $second->written);
        $this->assertSame(0, DB::table('stock_sync_items')->where('stock_sync_run_id', $second->runId)->count());
        $this->assertSame([1, 1, 0, 1], [StockSyncRun::find($first->runId)->skus_stock, StockSyncRun::find($first->runId)->skus_price, StockSyncRun::find($first->runId)->skus_used, StockSyncRun::find($first->runId)->skus_zeroed], 'the run row keeps what landed');
        $this->assertSame(0, StockSyncRun::find($second->runId)->skus_zeroed);
    }

    public function test_a_preview_leaves_no_change_pairs_and_does_not_count_as_an_application(): void
    {
        $ours = $this->product('tent');
        $variant = $this->variant($ours, '4743131038288', stock: 3, price: 1200);
        $supplier = $this->supplier();
        PreviewRun::of($supplier, $this->priceList([['Штрихкод', 'Назва', 'Ціна', 'Залишок'], ['4743131038288', 'Намет', 1500, 7]]));

        $this->assertSame(1, DB::table('stock_sync_items')->count());
        $this->assertSame(0, DB::table('stock_sync_items')->whereNotNull('stock_to')->count());
        $this->assertSame([], AppliedStock::lastByVariant());
        $this->assertSame(3, $variant->fresh()->stock);
    }
}
