<?php

namespace Tests\Feature\Suppliers;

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
 * P-525, docs/tasks/P-525-a-shared-key-updates-every-variant.md. The matcher picks nobody for a key that
 * several new variants carry - and the legacy runner then updates ALL of them (`sharedIdentifierPlan`,
 * Runner:1129). Each test below is one clause of the card.
 */
class SharedKeyUpdatesEveryVariantTest extends TestCase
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

        $path = tempnam(sys_get_temp_dir(), 'p525').'.xlsx';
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

    private const HEADER = ['Штрихкод', 'Назва', 'Ціна', 'Залишок'];

    /** @return array{0: CatalogueProductVariant, 1: CatalogueProductVariant, 2: CatalogueProductVariant} */
    private function twinsAndAUsed(): array
    {
        $redTent = $this->product('tent-red');
        $red = $this->variant($redTent, '4743131038289', stock: 1, price: 100);
        $blue = $this->variant($this->product('tent-blue'), '4743131038289', stock: null, price: 200);
        $used = $this->variant($redTent, '4743131038289', stock: null, price: 90, condition: 'used');

        return [$red, $blue, $used];
    }

    public function test_a_shared_key_updates_every_new_variant_and_leaves_the_used_one_aside(): void
    {
        [$red, $blue, $used] = $this->twinsAndAUsed();

        $result = ApplyRun::of($this->supplier(), $this->priceList([self::HEADER, ['4743131038289', 'Намет', 500, 4]]));

        $this->assertTrue($result->ok);
        $this->assertSame([4, 500.0], [$red->fresh()->stock, (float) $red->fresh()->price]);
        $this->assertSame([4, 500.0], [$blue->fresh()->stock, (float) $blue->fresh()->price], 'the second variant of the key is not left alone');
        $this->assertNull($used->fresh()->stock);
        $this->assertSame(90.0, (float) $used->fresh()->price, 'the used variant stays aside');
        $this->assertSame(['stock' => 2, 'price' => 2, 'used' => 0, 'zeroed' => 0], $result->written);
        $this->assertSame(['stock' => 0, 'price' => 0, 'used' => 0, 'zeroed' => 0], $result->drift());
    }

    public function test_the_preview_shows_what_the_application_does_and_the_two_leave_the_same_rows(): void
    {
        [$red, $blue] = $this->twinsAndAUsed();
        $supplier = $this->supplier();
        $rows = [self::HEADER, ['4743131038289', 'Намет', 500, 4]];

        $report = PreviewRun::of($supplier, $this->priceList($rows), save: true);
        $this->assertSame(1, $report->counters['rows_ambiguous'], 'the position stays ambiguous: the status is not taken away');
        $this->assertSame([2, 2], [$report->counters['skus_stock'], $report->counters['skus_price']]);
        $previewed = DB::table('stock_sync_items')->where('stock_sync_run_id', $report->runId)->orderBy('catalogue_product_variant_id')->get();
        $this->assertSame([$red->id, $blue->id], $previewed->pluck('catalogue_product_variant_id')->map(fn ($id) => (int) $id)->all(), 'a row per variant it will touch');
        $this->assertSame(0, DB::table('stock_sync_items')->whereNotNull('stock_to')->count(), 'and a preview is still not an application');

        $result = ApplyRun::of($supplier, $this->priceList($rows));
        $applied = DB::table('stock_sync_items')->where('stock_sync_run_id', $result->runId)->orderBy('catalogue_product_variant_id')->get();

        $this->assertSame($previewed->pluck('catalogue_product_variant_id')->all(), $applied->pluck('catalogue_product_variant_id')->all(), 'the same variants as the preview named');
        $this->assertSame(['ambiguous', 'ambiguous'], $applied->pluck('status')->all());
        $this->assertSame([[1, 4], [null, 4]], $applied->map(fn ($row) => [$row->stock_from, $row->stock_to])->all());
        $this->assertSame([[100.0, 500.0], [200.0, 500.0]], $applied->map(fn ($row) => [(float) $row->price_from, (float) $row->price_to])->all());
        $this->assertSame(['stock' => 0, 'price' => 0, 'used' => 0, 'zeroed' => 0], $result->drift());
        $this->assertSame([$red->id, $blue->id], array_keys(AppliedStock::lastByVariant()), 'the reconciliation reads the shared rows too');
    }

    public function test_the_price_switch_off_leaves_the_price_and_the_stock_switch_off_leaves_the_stock(): void
    {
        [$red, $blue] = $this->twinsAndAUsed();
        $rows = [self::HEADER, ['4743131038289', 'Намет', 500, 4]];

        $noPrice = ApplyRun::of($this->supplier(['update_price' => false]), $this->priceList($rows));
        $this->assertSame([4, 100.0], [$red->fresh()->stock, (float) $red->fresh()->price]);
        $this->assertSame([4, 200.0], [$blue->fresh()->stock, (float) $blue->fresh()->price]);
        $this->assertSame(['stock' => 2, 'price' => 0], ['stock' => $noPrice->written['stock'], 'price' => $noPrice->written['price']]);

        DB::table('catalogue_product_variants')->whereIn('id', [$red->id, $blue->id])->update(['stock' => 1, 'price' => 100]);
        $supplier = StockSyncSupplier::where('code', 'terra')->first();
        $supplier->update(['update_price' => true, 'update_stock' => false]);
        $noStock = ApplyRun::of($supplier->fresh(), $this->priceList($rows));
        $this->assertSame([1, 500.0], [$red->fresh()->stock, (float) $red->fresh()->price]);
        $this->assertSame([1, 500.0], [$blue->fresh()->stock, (float) $blue->fresh()->price]);
        $this->assertSame(['stock' => 0, 'price' => 2], ['stock' => $noStock->written['stock'], 'price' => $noStock->written['price']]);
    }

    public function test_the_preview_no_longer_says_that_nobody_was_chosen(): void
    {
        $this->twinsAndAUsed();

        $report = PreviewRun::of($this->supplier(), $this->priceList([self::HEADER, ['4743131038289', 'Намет', 500, 4]]), save: true);

        $messages = DB::table('stock_sync_items')->where('stock_sync_run_id', $report->runId)->orderBy('id')->pluck('message')->all();
        $this->assertSame([
            'Спільний ключ у 2 нових варіантах — оновляться всі: залишок, ціна',
            'Спільний ключ у 2 нових варіантах — оновляться всі: залишок, ціна',
        ], $messages);
        $this->assertStringNotContainsString('жоден не вибрано', implode('|', $messages));
    }

    public function test_the_counter_says_zero_when_the_database_already_holds_the_value(): void
    {
        [$red, $blue] = $this->twinsAndAUsed();
        $supplier = $this->supplier();
        $plan = PreviewRun::of($supplier, $this->priceList([self::HEADER, ['4743131038289', 'Намет', 500, 4]]), save: false);
        $this->assertSame(2, $plan->counters['skus_stock'], 'the plan does promise two changes');

        // Someone got there first with the red one only.
        $red->update(['stock' => 4, 'price' => 500]);
        $run = StockSyncRun::create(['stock_sync_supplier_id' => $supplier->id, 'mode' => StockSyncRunMode::Import, 'source_type' => 'folder', 'file_name' => 'x', 'status' => StockSyncRunStatus::Running, 'started_at' => now()]);

        $written = ApplyRun::write($plan, (int) $run->id, (int) $supplier->id);

        $this->assertSame(['stock' => 1, 'price' => 1, 'used' => 0, 'zeroed' => 0], $written, 'only the blue one really changed');
        $items = DB::table('stock_sync_items')->where('stock_sync_run_id', $run->id)->get();
        $this->assertSame([$blue->id], $items->pluck('catalogue_product_variant_id')->map(fn ($id) => (int) $id)->all(), 'and only it leaves a trace');
    }

    public function test_a_variant_with_two_ambiguous_keys_is_planned_once_under_the_first_of_them(): void
    {
        $a = $this->variant($this->product('one'), "4743131038289\n4743131038290", stock: 0, price: 10);
        $b = $this->variant($this->product('two'), "4743131038289\n4743131038290", stock: 0, price: 10);

        $result = ApplyRun::of($this->supplier(), $this->priceList([
            self::HEADER,
            ['4743131038290', 'Друга', 700, 9],
            ['4743131038289', 'Перша', 500, 4],
        ]));

        $this->assertSame([4, 500.0], [$a->fresh()->stock, (float) $a->fresh()->price], 'the variant\'s FIRST key wins, not the file\'s first row');
        $this->assertSame([4, 500.0], [$b->fresh()->stock, (float) $b->fresh()->price]);
        $this->assertSame(['stock' => 2, 'price' => 2, 'used' => 0, 'zeroed' => 0], $result->written);
        $this->assertSame(0, $result->drift()['stock']);
    }
}
