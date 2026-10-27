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
use App\Modules\Suppliers\Models\StockSyncItem;
use App\Modules\Suppliers\Models\StockSyncRun;
use App\Modules\Suppliers\Models\StockSyncSupplier;
use App\Modules\Suppliers\PriceList\Source\FetchedFile;
use App\Modules\Suppliers\Sync\PreviewRun;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\Concerns\HoldsTheSuppliersStock;
use Tests\TestCase;
use ZipArchive;

/**
 * P-489, docs/tasks/P-489-the-dry-run-and-its-report.md. A dry run on a real .xlsx built here, and the
 * one thing it must never do: change a row of the catalogue. Two tests measure that by number -
 * variants, their prices AND their stocks, before and after.
 */
class PriceListPreviewTest extends TestCase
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

        $path = tempnam(sys_get_temp_dir(), 'p489').'.xlsx';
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
        $option = CatalogueAttributeValueOption::firstOrCreate(
            ['catalogue_attribute_id' => $attribute->id, 'value' => $brand],
            ['sort' => 0],
        );
        CatalogueAttributeValue::create([
            'catalogue_product_id' => $product->id,
            'catalogue_attribute_id' => $attribute->id,
            'catalogue_attribute_value_option_id' => $option->id,
            'sort' => 0,
        ]);
    }

    private function snapshot(): array
    {
        return DB::table('catalogue_product_variants')->orderBy('id')->get(['id', 'stock', 'price'])->map(fn ($row) => (array) $row)->all();
    }

    public function test_the_dry_run_says_what_would_change_as_a_difference_and_changes_nothing(): void
    {
        $tent = $this->product('tent');
        $matched = $this->variant($tent, '4743131038288', stock: 3, price: 1200);
        $used = $this->variant($tent, null, stock: null, price: 900, condition: 'used');
        $twinA = $this->variant($this->product('twin-a'), '4743131038289', stock: 1, price: 100);
        $twinB = $this->variant($this->product('twin-b'), '4743131038289', stock: 1, price: 100);

        $before = $this->snapshot();
        $file = $this->priceList([
            ['Штрихкод', 'Назва', 'Ціна', 'Залишок'],
            ['4743131038288', 'Намет Terra', 1320, 0],
            ['4743131038289', 'Близнюк', 500, 2],
            ['9999999999999', 'Чого в нас немає', 700, 4],
        ]);

        $report = PreviewRun::of($this->supplier(), $file, save: false);

        $this->assertSame([
            'rows_total' => 4, 'rows_valid' => 3, 'rows_matched' => 1, 'rows_unmatched' => 1, 'rows_ambiguous' => 1,
            // P-525: the two twins of the ambiguous key are updated as well - 1 matched + 2 shared.
            'skus_stock' => 3, 'skus_price' => 3, 'skus_used' => 1, 'skus_zeroed' => 0,
        ], $report->counters);

        $row = $report->changing()[0];
        $this->assertSame($matched->id, $row['variant_id']);
        $this->assertSame(['from' => 3, 'to' => 0], $row['changes']['stock'], 'the stock as a difference: було 3 — стане 0');
        $this->assertSame(['from' => 1200.0, 'to' => 1320.0], $row['changes']['price'], 'and the price the same way');
        $this->assertSame([['variant_id' => $used->id, 'from' => 900.0, 'to' => 1000.0]], $row['changes']['used'], '1320 × 0.7 = 924, up to 1000');

        $this->assertSame('9999999999999', $report->of('unmatched')[0]['match_key'], 'what did not match is named, not counted');
        $this->assertSame(2, $report->of('ambiguous')[0]['candidates']);
        $this->assertNull($report->of('ambiguous')[0]['variant_id']);

        $this->assertSame($before, $this->snapshot(), 'not one stock and not one price moved');
        $this->assertSame(0, StockSyncRun::count(), 'and with save: false there is no trace of the run either');
        $this->assertSame(0, StockSyncItem::count());
        $this->assertSame([$twinA->id, $twinB->id], [$twinA->fresh()->id, $twinB->fresh()->id]);
    }

    public function test_the_run_and_its_rows_are_kept_so_the_report_reads_a_second_time(): void
    {
        $tent = $this->product('tent');
        $this->variant($tent, '4743131038288', stock: 3, price: 1200);
        $supplier = $this->supplier();
        $file = $this->priceList([
            ['Штрихкод', 'Назва', 'Ціна', 'Залишок'],
            ['4743131038288', 'Намет Terra', 1320, 0],
            ['9999999999999', 'Чого в нас немає', 700, 4],
        ]);

        $before = $this->snapshot();
        $report = PreviewRun::of($supplier, $file, save: true);

        $this->assertNotNull($report->runId);
        $run = StockSyncRun::find($report->runId);
        $this->assertSame(StockSyncRunMode::Preview, $run->mode);
        $this->assertSame('prices.xlsx', $run->file_name);
        $this->assertSame([2, 1, 1], [$run->rows_valid, $run->rows_matched, $run->rows_unmatched]);
        $this->assertNotNull($run->finished_at);

        // The second reading takes no file at all: the rows are in the run's own table.
        $items = StockSyncItem::where('stock_sync_run_id', $run->id)->orderBy('row_number')->get();
        $this->assertCount(2, $items);
        $this->assertSame('matched', $items[0]->status->value);
        $this->assertSame('Намет Terra', $items[0]->name);
        $this->assertSame('1000.0000', $items[0]->used_price, 'the derived used price travels into the row');
        $this->assertSame('Немає в каталозі', $items[1]->message);
        $this->assertSame(3, $items[1]->row_number, "and the number is the file's own: the header is row 1");

        $this->assertSame($before, $this->snapshot(), 'the run tables are written, the catalogue is not');
    }

    public function test_a_switch_that_is_off_produces_no_difference_at_all(): void
    {
        $tent = $this->product('tent');
        $this->variant($tent, '4743131038288', stock: 3, price: 1200);
        $this->variant($tent, null, stock: null, price: 900, condition: 'used');

        $file = $this->priceList([
            ['Штрихкод', 'Назва', 'Ціна', 'Залишок'],
            ['4743131038288', 'Намет Terra', 1320, 0],
        ]);
        $report = PreviewRun::of($this->supplier([
            'update_stock' => false, 'update_price' => false, 'used_update' => false,
        ]), $file, save: false);

        $this->assertSame([], $report->changing(), 'nothing is proposed that nobody would apply');
        $this->assertSame([0, 0, 0], [$report->counters['skus_stock'], $report->counters['skus_price'], $report->counters['skus_used']]);
        $this->assertSame(1, $report->counters['rows_matched'], 'the row still matched - only the change is absent');
    }

    public function test_what_would_be_zeroed_is_the_suppliers_own_brand_and_nothing_else(): void
    {
        $ours = $this->product('terra-tent');
        $this->brandOf($ours, 'Terra Incognita (Україна)');
        $supplied = $this->variant($ours, '4743131038288', stock: 5, price: 100);
        $absent = $this->variant($ours, '4743131000001', stock: 7, price: 200);
        $alreadyZero = $this->variant($ours, '4743131000002', stock: 0, price: 200);
        $noKey = $this->variant($ours, null, stock: 4, price: 200);
        $usedOne = $this->variant($ours, '4743131000003', stock: 9, price: 200, condition: 'used');

        $other = $this->product('elan-skis');
        $this->brandOf($other, 'Elan');
        $strangersStock = $this->variant($other, '4743131000004', stock: 8, price: 300);

        $before = $this->snapshot();
        $file = $this->priceList([
            ['Штрихкод', 'Назва', 'Ціна', 'Залишок'],
            ['4743131038288', 'Намет Terra', 100, 2],
        ]);
        $report = PreviewRun::of($this->supplier(['zero_missing' => true, 'update_stock' => true]), $file, save: false);

        $this->assertSame([$absent->id], array_column($report->zeroed, 'variant_id'), 'the supplied one, the already-zero one, the keyless one, the used one and another brand are all left alone');
        $this->assertSame(7, $report->zeroed[0]['stock_from'], 'and the report says what it was, not only that it would be 0');
        $this->assertSame(1, $report->counters['skus_zeroed']);
        $this->assertSame($before, $this->snapshot());
        $this->assertSame([5, 0, 4, 9, 8], [
            $supplied->fresh()->stock, $alreadyZero->fresh()->stock, $noKey->fresh()->stock, $usedOne->fresh()->stock, $strangersStock->fresh()->stock,
        ]);
    }

    public function test_a_profile_without_brands_zeroes_nothing(): void
    {
        $ours = $this->product('terra-tent');
        $this->brandOf($ours, 'Terra Incognita');
        $this->variant($ours, '4743131000001', stock: 7, price: 200);

        $file = $this->priceList([['Штрихкод', 'Назва', 'Ціна', 'Залишок'], ['4743131038288', 'Намет', 100, 2]]);
        $report = PreviewRun::of($this->supplier(['zero_missing' => true, 'brands' => []]), $file, save: false);

        $this->assertSame([], $report->zeroed, 'no brands named: the scope is not guessed, so nothing is zeroed');
    }

    public function test_rows_with_the_same_key_are_one_row_of_the_report(): void
    {
        $tent = $this->product('tent');
        $this->variant($tent, '4743131038288', stock: 0, price: 100);

        $file = $this->priceList([
            ['Штрихкод', 'Назва', 'Ціна', 'Залишок'],
            ['4743131038288', 'Намет, синій', 1000, 2],
            ['4743131038288', 'Намет, зелений', 1100, 3],
        ]);
        $report = PreviewRun::of($this->supplier(), $file, save: false);

        $this->assertSame(1, $report->counters['rows_valid'], 'one article, one row - the quantity adds up (P-486)');
        $this->assertSame(5, $report->rows[0]['quantity']);
        $this->assertSame(1100.0, $report->rows[0]['price'], 'and the price is the last non-zero one');
    }
}
