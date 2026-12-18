<?php

namespace Tests\Feature\Suppliers;

use App\Models\User;
use App\Modules\Rental\Enums\AttributeStatus;
use App\Modules\Rental\Enums\AttributeValueType;
use App\Modules\Rental\Models\CatalogueAttribute;
use App\Modules\Rental\Models\CatalogueAttributeValue;
use App\Modules\Rental\Models\CatalogueAttributeValueOption;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Suppliers\Enums\StockSyncItemStatus;
use App\Modules\Suppliers\Enums\StockSyncRunMode;
use App\Modules\Suppliers\Enums\StockSyncRunStatus;
use App\Modules\Suppliers\Filament\Resources\StockSyncSuppliers\Pages\ListStockSyncRuns;
use App\Modules\Suppliers\Filament\Resources\StockSyncSuppliers\Pages\ViewStockSyncRun;
use App\Modules\Suppliers\Filament\Resources\StockSyncSuppliers\StockSyncSupplierResource;
use App\Modules\Suppliers\Models\StockSyncItem;
use App\Modules\Suppliers\Models\StockSyncRun;
use App\Modules\Suppliers\Models\StockSyncSupplier;
use App\Modules\Suppliers\PriceList\Source\SavedPriceFile;
use App\Modules\Suppliers\Sync\ApplyRun;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\Concerns\HoldsTheSuppliersStock;
use Tests\TestCase;
use ZipArchive;

/**
 * docs/tasks/P-534: the runs of the sync on a screen. Every run in these tests is made IN the test, never read
 * from the development database.
 */
class StockSyncRunsScreenTest extends TestCase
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

    protected function setUp(): void
    {
        parent::setUp();

        // P-680: a Livewire test builds the panel WITHOUT its middleware, so nothing pins the
        // language and `app.locale` - `en` - answers `__()`. Over HTTP `SetAdminLocale` pins it
        // from the user, defaulting to `locales.default` (P-671/P-672); this is that same pin.
        app()->setLocale((string) config('locales.default'));
        Storage::fake('local');
        $this->actingAs(User::factory()->fullAccess()->create());
    }

    /** @param  list<array<int, string|int|float>>  $rows */
    private function priceList(array $rows): string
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

        $path = tempnam(sys_get_temp_dir(), 'p534').'.xlsx';
        $this->files[] = $path;
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Прайс" sheetId="1" r:id="rId1"/></sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/></Relationships>');
        $zip->addFromString('xl/worksheets/sheet1.xml', $sheet);
        $zip->close();

        return $path;
    }

    private function supplier(): StockSyncSupplier
    {
        return StockSyncSupplier::create([
            'code' => 'terra', 'name' => 'Terra Incognita', 'source_type' => 'upload', 'skip_rows' => 1,
            'column_map' => ['match' => 'barcode', 'match_target' => 'scanbarcode', 'barcode' => 0, 'name' => 1, 'price' => 2, 'quantity' => 3, 'quantity_mode' => 'number'],
            'brands' => ['Terra Incognita'], 'zero_missing' => false,
        ]);
    }

    private function variant(CatalogueProduct $product, string $barcode, int $stock, float $price): CatalogueProductVariant
    {
        $variant = CatalogueProductVariant::create([
            'catalogue_product_id' => $product->id, 'condition' => 'new', 'barcode' => $barcode,
            'price' => $price, 'stock' => $stock, 'is_available' => true, 'sort' => 0,
        ]);
        $this->supplierRow($variant, $stock);

        return $variant;
    }

    /** A profile with a saved price list: one variant changes (3 -> 7, 1200 -> 1500), one already matches. */
    private function world(): array
    {
        $supplier = $this->supplier();
        $changing = $this->variant($this->product('tent'), '4743131038288', 3, 1200);
        $same = $this->variant($this->product('mat'), '4743131000002', 5, 300);
        $path = $this->priceList([
            ['Штрихкод', 'Назва', 'Ціна', 'Залишок'],
            ['4743131038288', 'Намет', 1500, 7],
            ['4743131000002', 'Килимок', 300, 5],
            ['9999999999999', 'Чужа річ', 10, 1],
        ]);
        SavedPriceFile::put($supplier, $path, 'prices.xlsx');

        return [$supplier, $changing, $same, $path];
    }

    public function test_the_list_shows_the_numbers_of_the_table_for_a_run_made_in_the_test(): void
    {
        [$supplier] = $this->world();
        $result = ApplyRun::of($supplier, userId: auth()->id());
        $run = StockSyncRun::findOrFail($result->runId);
        $run->update(['started_at' => '2026-10-28 10:00:00', 'finished_at' => '2026-10-28 10:00:04']);

        $page = Livewire::test(ListStockSyncRuns::class)->assertCanSeeTableRecords([$run]);
        foreach (['rows_total', 'rows_matched', 'skus_stock', 'skus_price', 'skus_used', 'skus_zeroed', 'file_name'] as $column) {
            $page->assertTableColumnStateSet($column, $run->fresh()->$column, $run);
        }
        $page->assertTableColumnStateSet('supplier.name', 'Terra Incognita', $run)
            ->assertTableColumnStateSet('user.name', auth()->user()->name, $run)
            ->assertTableColumnStateSet('took_seconds', 4, $run)
            ->assertTableColumnFormattedStateSet('mode', 'Застосування', $run)
            ->assertTableColumnFormattedStateSet('status', 'Готово', $run);
        $this->assertSame([4, 3, 1, 1], [$run->rows_total, $run->rows_valid, $run->skus_stock, $run->skus_price], 'the run is the one the fixture promised');
    }

    public function test_the_screen_counts_nothing_a_run_that_disagrees_with_its_rows_is_shown_as_the_table_has_it(): void
    {
        [$supplier] = $this->world();
        $run = StockSyncRun::create([
            'stock_sync_supplier_id' => $supplier->id, 'mode' => StockSyncRunMode::Import, 'source_type' => 'upload',
            'file_name' => 'x.xlsx', 'status' => StockSyncRunStatus::Done, 'rows_total' => 999, 'rows_matched' => 777,
            'skus_stock' => 555, 'skus_price' => 444, 'skus_used' => 333, 'skus_zeroed' => 222, 'started_at' => now(),
        ]);
        StockSyncItem::create($this->item($run, 1, ['stock_from' => 1, 'stock_to' => 2]));

        $page = Livewire::test(ListStockSyncRuns::class);
        foreach (['rows_total' => 999, 'rows_matched' => 777, 'skus_stock' => 555, 'skus_price' => 444, 'skus_used' => 333, 'skus_zeroed' => 222] as $column => $value) {
            $page->assertTableColumnStateSet($column, $value, $run);
        }
        $page->assertTableColumnStateSet('took_seconds', null, $run);

        $sources = file_get_contents(app_path('Modules/Suppliers/Filament/Resources/StockSyncSuppliers/Pages/ListStockSyncRuns.php'))
            .file_get_contents(app_path('Modules/Suppliers/Filament/Resources/StockSyncSuppliers/Pages/ViewStockSyncRun.php'))
            .file_get_contents(resource_path('views/filament/suppliers/runs.blade.php'))
            .file_get_contents(resource_path('views/filament/suppliers/run.blade.php'));
        $this->assertDoesNotMatchRegularExpression('/->count\(|\bcount\(|sum\(|\bavg\(|->max\(|->min\(/', $sources, 'no number of a run is computed by the screen');
    }

    /** @param  array<string, mixed>  $fields */
    private function item(StockSyncRun $run, int $row, array $fields = []): array
    {
        return array_merge([
            'stock_sync_run_id' => $run->id, 'stock_sync_supplier_id' => $run->stock_sync_supplier_id, 'row_number' => $row,
            'match_key' => 'k'.$row, 'barcode' => '', 'vendor_code' => 'A'.$row, 'name' => 'Позиція '.$row, 'brand' => '', 'color' => '',
            'size' => '', 'price' => 0, 'price_opt' => 0, 'quantity' => 0, 'used_price' => 0, 'status' => 'matched', 'message' => '',
        ], $fields);
    }

    public function test_a_touched_row_shows_was_and_became_and_an_untouched_position_has_no_row_and_a_preview_no_pair(): void
    {
        [$supplier, $changing, $same] = $this->world();

        $applied = ApplyRun::of($supplier);
        $items = StockSyncItem::where('stock_sync_run_id', $applied->runId)->get();
        $this->assertCount(1, $items, 'the changing position has a row; the one that already matched has none');
        $changed = $items->first();
        $this->assertSame($changing->id, $changed->catalogue_product_variant_id);
        $this->assertNotSame($same->id, $changed->catalogue_product_variant_id);

        Livewire::test(ViewStockSyncRun::class, ['record' => $applied->runId])->assertCanSeeTableRecords($items)
            ->assertTableColumnStateSet('stock_change', '3 → 7', $changed)
            ->assertTableColumnStateSet('price_change', '1 200 → 1 500', $changed)
            ->assertTableColumnStateSet('used_price_change', null, $changed);

        // The same list, previewed: its rows are the positions READ, and none carries a pair (a preview writes none).
        $preview = StockSyncRun::create(['stock_sync_supplier_id' => $supplier->id, 'mode' => StockSyncRunMode::Preview, 'source_type' => 'upload', 'status' => StockSyncRunStatus::Done, 'started_at' => now()]);
        $read = StockSyncItem::create($this->item($preview, 1));
        Livewire::test(ViewStockSyncRun::class, ['record' => $preview->id])->assertCanSeeTableRecords([$read])
            ->assertTableColumnStateSet('stock_change', null, $read)
            ->assertTableColumnStateSet('price_change', null, $read);
    }

    /**
     * P-684: the search field over the list. The two columns it searches show a COMPUTED value - the article is
     * the row's own or the variant's, the name is the row's own or the product's translation - so a plain
     * `searchable()` on the column name would find only the rows that carry the words themselves, and miss
     * exactly the old runs that hold ids and nothing else. Both halves are asserted here, in one run, so that a
     * search narrowing to the wrong half cannot pass.
     */
    public function test_the_search_finds_a_row_by_the_variants_article_and_by_the_products_translated_name(): void
    {
        [$supplier] = $this->world();
        $run = StockSyncRun::create(['stock_sync_supplier_id' => $supplier->id, 'mode' => StockSyncRunMode::Import, 'source_type' => 'upload', 'status' => StockSyncRunStatus::Done, 'started_at' => now()]);

        // The row of an old run: no words of its own, only the two ids.
        $product = $this->product('old-row', uk: 'Намет старого прогону', ru: 'Палатка старого прогона');
        $variant = $this->variant($product, '4743131000777', 5, 100);
        $variant->update(['article' => 'TE-0777']);
        $silent = StockSyncItem::create($this->item($run, 1, [
            'vendor_code' => '', 'name' => '', 'catalogue_product_id' => $product->id, 'catalogue_product_variant_id' => $variant->id,
        ]));

        // And a row that speaks for itself, to be the one the search must EXCLUDE.
        $spoken = StockSyncItem::create($this->item($run, 2, ['vendor_code' => 'ZZ-0001', 'name' => 'Зовсім інша позиція']));

        // By the article that lives on the variant.
        Livewire::test(ViewStockSyncRun::class, ['record' => $run->id])
            ->searchTable('TE-0777')
            ->assertCanSeeTableRecords([$silent])
            ->assertCanNotSeeTableRecords([$spoken]);

        // By a part of the product's translated name.
        Livewire::test(ViewStockSyncRun::class, ['record' => $run->id])
            ->searchTable('старого прогону')
            ->assertCanSeeTableRecords([$silent])
            ->assertCanNotSeeTableRecords([$spoken]);

        // The row's own column still answers, and an empty search shows the list as it was.
        Livewire::test(ViewStockSyncRun::class, ['record' => $run->id])
            ->searchTable('ZZ-0001')
            ->assertCanSeeTableRecords([$spoken])
            ->assertCanNotSeeTableRecords([$silent]);

        Livewire::test(ViewStockSyncRun::class, ['record' => $run->id])
            ->searchTable('')
            ->assertCanSeeTableRecords([$silent, $spoken]);
    }

    /** P-684: the state the owner asks for by name. The filter's words are the column's own, so they cannot drift. */
    public function test_the_state_filter_narrows_the_list_and_resets(): void
    {
        [$supplier] = $this->world();
        $run = StockSyncRun::create(['stock_sync_supplier_id' => $supplier->id, 'mode' => StockSyncRunMode::Import, 'source_type' => 'upload', 'status' => StockSyncRunStatus::Done, 'started_at' => now()]);
        $matched = StockSyncItem::create($this->item($run, 1));
        $unmatched = StockSyncItem::create($this->item($run, 2, ['status' => 'unmatched', 'vendor_code' => 'NEW-1']));

        Livewire::test(ViewStockSyncRun::class, ['record' => $run->id])
            ->filterTable('status', StockSyncItemStatus::Unmatched->value)
            ->assertCanSeeTableRecords([$unmatched])
            ->assertCanNotSeeTableRecords([$matched])
            ->filterTable('status', null)
            ->assertCanSeeTableRecords([$matched, $unmatched]);
    }

    public function test_an_application_shows_the_zeroed_one_with_its_pair(): void
    {
        [$supplier] = $this->world();
        $supplier->update(['zero_missing' => true]);
        $vanished = $this->variant($this->product('gone'), '4743131000001', 9, 200);
        $this->brandOf($vanished);

        $result = ApplyRun::of($supplier);
        $zeroed = StockSyncItem::where('stock_sync_run_id', $result->runId)->where('status', 'zeroed')->first();
        $this->assertNotNull($zeroed, 'the fixture really zeroes one');

        Livewire::test(ViewStockSyncRun::class, ['record' => $result->runId])
            ->assertTableColumnStateSet('stock_change', '9 → 0', $zeroed)
            ->assertTableColumnStateSet('price_change', null, $zeroed)
            ->assertTableColumnFormattedStateSet('status', 'Обнулено', $zeroed);
    }

    /**
     * P-658: a zeroed row says WHAT it zeroed. There is no line in the price list behind it - that is the
     * whole reason it exists - so the two columns the file fills are taken from OUR side: the article of the
     * variant and the name of its product. They are written INTO the row, not resolved on the screen, so
     * the log stays a snapshot like every other row of it.
     */
    public function test_a_zeroed_row_carries_the_article_and_the_name_of_what_it_zeroed(): void
    {
        [$supplier] = $this->world();
        $supplier->update(['zero_missing' => true]);
        $product = $this->product('gone', uk: 'Намет, якого не стало', ru: 'Палатка, которой не стало');
        $vanished = $this->variant($product, '4743131000001', 9, 200);
        $vanished->update(['article' => 'TE-0042']);
        $this->brandOf($vanished);

        $result = ApplyRun::of($supplier);
        $zeroed = StockSyncItem::where('stock_sync_run_id', $result->runId)->where('status', 'zeroed')->first();
        $this->assertNotNull($zeroed, 'the fixture really zeroes one');

        $this->assertSame('TE-0042', $zeroed->vendor_code, 'the row itself holds the article of our variant');
        $this->assertSame('Палатка, которой не стало', $zeroed->name, 'and the name of its product, ru first as every catalogue screen reads it');
        $this->assertSame($vanished->id, $zeroed->catalogue_product_variant_id);

        Livewire::test(ViewStockSyncRun::class, ['record' => $result->runId])
            ->assertTableColumnStateSet('vendor_code', 'TE-0042', $zeroed)
            ->assertTableColumnStateSet('name', 'Палатка, которой не стало', $zeroed);

        // The matched row beside it is untouched: it still says what the FILE said, not what we hold.
        $matched = StockSyncItem::where('stock_sync_run_id', $result->runId)->where('status', 'matched')->first();
        $this->assertNotNull($matched);
        $this->assertSame('Намет', $matched->name, 'a matched row is still the file\'s own words');
    }

    /**
     * P-659: and the «Рядок» of such a row is «—», not 0. There is no line in the file behind it, so 0 is a
     * SENTINEL - and one the sort leans on, which is how the zeroed rows come first. So it stays in the
     * database and goes only in the showing, and the column asks the row's STATUS rather than comparing the
     * number with zero.
     */
    public function test_a_zeroed_row_has_no_number_of_its_own_but_keeps_the_zero_that_sorts_it(): void
    {
        [$supplier] = $this->world();
        $supplier->update(['zero_missing' => true]);
        $vanished = $this->variant($this->product('gone'), '4743131000001', 9, 200);
        $this->brandOf($vanished);

        $result = ApplyRun::of($supplier);
        $zeroed = StockSyncItem::where('stock_sync_run_id', $result->runId)->where('status', 'zeroed')->first();
        $matched = StockSyncItem::where('stock_sync_run_id', $result->runId)->where('status', 'matched')->first();
        $this->assertNotNull($zeroed, 'the fixture really zeroes one');
        $this->assertNotNull($matched, 'and really matches one');

        $this->assertSame(0, $zeroed->row_number, 'the sentinel stays in the table: the sort is built on it');
        $this->assertSame(2, $matched->row_number, 'a matched row keeps the number of its line in the file');

        Livewire::test(ViewStockSyncRun::class, ['record' => $result->runId])
            ->assertTableColumnStateSet('row_number', null, $zeroed)
            ->assertTableColumnStateSet('row_number', '2', $matched)
            ->assertCanSeeTableRecords([$zeroed, $matched], inOrder: true);
    }

    /**
     * P-658, the other half: runs made BEFORE the card hold the ids and no words, and the owner's own run is
     * one of them. The screen resolves those two through the ids it already stored, so an old run reads too.
     * A variant deleted since (P-333) leaves the «—» the log honestly has - that is the second case here.
     */
    public function test_a_run_made_before_the_card_still_names_what_it_zeroed(): void
    {
        $supplier = $this->supplier();
        $product = $this->product('older', uk: 'Старий намет', ru: 'Старая палатка');
        $variant = $this->variant($product, '4743131000009', 4, 150);
        $variant->update(['article' => 'OLD-7']);

        $run = StockSyncRun::create([
            'stock_sync_supplier_id' => $supplier->id, 'mode' => StockSyncRunMode::Import, 'source_type' => 'upload',
            'status' => StockSyncRunStatus::Done, 'started_at' => now(),
        ]);
        $old = StockSyncItem::create($this->item($run, 0, [
            'match_key' => '', 'vendor_code' => '', 'name' => '', 'status' => 'zeroed',
            'message' => 'Немає у прайсі — обнулено', 'stock_from' => 4, 'stock_to' => 0,
            'catalogue_product_id' => $product->id, 'catalogue_product_variant_id' => $variant->id,
        ]));
        $orphan = StockSyncItem::create($this->item($run, 0, [
            'match_key' => '', 'vendor_code' => '', 'name' => '', 'status' => 'zeroed',
            'message' => 'Немає у прайсі — обнулено', 'stock_from' => 1, 'stock_to' => 0,
            'catalogue_product_id' => null, 'catalogue_product_variant_id' => null,
        ]));

        Livewire::test(ViewStockSyncRun::class, ['record' => $run->id])
            ->assertTableColumnStateSet('vendor_code', 'OLD-7', $old)
            // P-670: the admin names a thing in Ukrainian; «Старая палатка» is this product's Russian name.
            ->assertTableColumnStateSet('name', 'Старий намет', $old)
            ->assertTableColumnStateSet('vendor_code', null, $orphan)
            ->assertTableColumnStateSet('name', null, $orphan);
    }

    private function brandOf(CatalogueProductVariant $variant): string
    {
        $attribute = CatalogueAttribute::firstOrCreate(
            ['code' => 'brand'],
            ['value_type' => AttributeValueType::Varchar, 'is_selectable' => true, 'is_multiple' => false, 'status' => AttributeStatus::Public, 'sort' => 0],
        );
        $option = CatalogueAttributeValueOption::firstOrCreate(['catalogue_attribute_id' => $attribute->id, 'value' => 'Terra Incognita'], ['sort' => 0]);
        CatalogueAttributeValue::create([
            'catalogue_product_id' => $variant->catalogue_product_id, 'catalogue_attribute_id' => $attribute->id,
            'catalogue_attribute_value_option_id' => $option->id, 'sort' => 0,
        ]);

        return '';
    }

    public function test_a_failed_run_shows_its_reason_on_the_screen_over_http(): void
    {
        $supplier = $this->supplier();
        $run = StockSyncRun::create([
            'stock_sync_supplier_id' => $supplier->id, 'mode' => StockSyncRunMode::Import, 'source_type' => 'upload',
            'file_name' => 'broken.xlsx', 'status' => StockSyncRunStatus::Failed, 'error' => 'Файл пошкоджено: немає workbook.xml', 'started_at' => now(),
        ]);

        $this->get(StockSyncSupplierResource::getUrl('run', ['record' => $run->id]))
            ->assertOk()->assertSee('Прогін #'.$run->id)->assertSee('Причина:')->assertSee('Файл пошкоджено: немає workbook.xml')->assertSee('Помилка');
        $this->get(StockSyncSupplierResource::getUrl('runs'))->assertOk()->assertSee('broken.xlsx')->assertSee('Terra Incognita');

        $ok = StockSyncRun::create([
            'stock_sync_supplier_id' => $supplier->id, 'mode' => StockSyncRunMode::Preview, 'source_type' => 'upload',
            'file_name' => 'fine.xlsx', 'status' => StockSyncRunStatus::Done, 'started_at' => now(),
        ]);
        $this->get(StockSyncSupplierResource::getUrl('run', ['record' => $ok->id]))->assertOk()->assertDontSee('Причина:');
    }

    public function test_the_screen_gives_the_same_counters_as_the_command(): void
    {
        [$supplier, $changing, $same, $path] = $this->world();
        $columns = ['rows_total', 'rows_valid', 'rows_matched', 'rows_unmatched', 'rows_ambiguous', 'skus_stock', 'skus_price', 'skus_used', 'skus_zeroed'];

        $this->artisan('suppliers:sync:apply', ['supplier' => 'terra', '--file' => $path, '--yes' => true])->assertSuccessful();
        $byCommand = StockSyncRun::firstOrFail();
        $commandCounters = $byCommand->only($columns);
        $commandCatalogue = $changing->fresh()->only(['stock', 'price']);
        $this->assertSame(7, $changing->fresh()->stock);

        // The same starting state again: the catalogue back, the command's run gone.
        DB::table('catalogue_product_variants')->where('id', $changing->id)->update(['stock' => 3, 'price' => 1200]);
        $this->supplierRow($changing, 3);
        StockSyncRun::query()->delete();

        Livewire::test(ListStockSyncRuns::class)->callAction('apply', ['supplier' => $supplier->id])->assertHasNoActionErrors();
        $byScreen = StockSyncRun::firstOrFail();

        $this->assertSame($commandCounters, $byScreen->only($columns));
        $this->assertEquals($commandCatalogue, $changing->fresh()->only(['stock', 'price']));
        $this->assertSame(StockSyncRunStatus::Done, $byScreen->status);
        $this->assertSame(auth()->id(), $byScreen->user_id, 'the screen, unlike the command, knows who pressed it');
    }

    public function test_applying_asks_for_confirmation_and_names_the_database_and_writes_nothing_before_it(): void
    {
        [$supplier, $changing] = $this->world();

        $page = Livewire::test(ListStockSyncRuns::class)->mountAction('apply');
        $action = $page->instance()->getMountedAction();
        $this->assertTrue($action->isConfirmationRequired(), 'the application asks');
        $this->assertStringContainsString('Це ЗМІНИТЬ каталог у базі: '.DB::connection()->getDatabaseName(), (string) $action->getModalDescription());
        $this->assertSame(3, $changing->fresh()->stock, 'opening the question writes nothing');
        $this->assertSame(0, StockSyncRun::count());

        $page->callMountedAction()->assertHasActionErrors(['supplier' => 'required']);
        $this->assertSame(3, $changing->fresh()->stock, 'a confirmation without a profile chosen writes nothing either');

        $page = Livewire::test(ListStockSyncRuns::class)->callAction('apply', ['supplier' => $supplier->id]);
        $this->assertSame(7, $changing->fresh()->stock);
        $this->assertNotNull($page);
    }

    public function test_the_preview_from_the_screen_leaves_a_run_and_changes_no_catalogue(): void
    {
        [$supplier, $changing] = $this->world();

        Livewire::test(ListStockSyncRuns::class)->callAction('preview', ['supplier' => $supplier->id])->assertHasNoActionErrors();

        $run = StockSyncRun::firstOrFail();
        $this->assertSame(StockSyncRunMode::Preview, $run->mode);
        $this->assertSame(auth()->id(), $run->user_id);
        $this->assertSame(3, $changing->fresh()->stock);
        $this->assertSame(1200.0, (float) $changing->fresh()->price);
        $this->assertGreaterThan(0, $run->items()->count(), 'a preview keeps the rows it read');
    }

    public function test_deleting_the_saved_file_leaves_the_runs_and_their_rows(): void
    {
        [$supplier] = $this->world();
        ApplyRun::of($supplier);
        $runs = StockSyncRun::count();
        $rows = StockSyncItem::count();
        $this->assertGreaterThan(0, $rows);
        $this->assertNotNull(SavedPriceFile::get($supplier));

        Livewire::test(ListStockSyncRuns::class)->assertActionVisible('forgetFile')
            ->callAction('forgetFile', ['supplier' => $supplier->id])->assertHasNoActionErrors();

        $this->assertNull(SavedPriceFile::get($supplier), 'the file is gone');
        $this->assertNull(SavedPriceFile::meta($supplier), 'and its meta');
        $this->assertSame($runs, StockSyncRun::count());
        $this->assertSame($rows, StockSyncItem::count());
        Livewire::test(ListStockSyncRuns::class)->assertActionHidden('forgetFile');
    }

    public function test_the_screen_lives_under_the_power_of_the_profiles(): void
    {
        $supplier = $this->supplier();
        $run = StockSyncRun::create(['stock_sync_supplier_id' => $supplier->id, 'mode' => StockSyncRunMode::Preview, 'source_type' => 'upload', 'status' => StockSyncRunStatus::Done, 'started_at' => now()]);
        $this->get(StockSyncSupplierResource::getUrl('runs'))->assertOk();

        $this->actingAs(User::factory()->create());
        $this->get(StockSyncSupplierResource::getUrl('runs'))->assertForbidden();

        // In the panel, but holding a power that owns no part of this screen: the resource's own answer must refuse.
        $this->actingAs(User::factory()->staff()->create());
        $this->get(StockSyncSupplierResource::getUrl('index'))->assertForbidden();
        $this->get(StockSyncSupplierResource::getUrl('runs'))->assertForbidden();
        $this->get(StockSyncSupplierResource::getUrl('run', ['record' => $run->id]))->assertForbidden();
    }

    public function test_the_list_of_profiles_leads_to_the_runs(): void
    {
        $this->supplier();
        $this->get(StockSyncSupplierResource::getUrl('index'))->assertOk()->assertSee(StockSyncSupplierResource::getUrl('runs'), false);
    }
}
