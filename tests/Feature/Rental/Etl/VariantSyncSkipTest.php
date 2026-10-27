<?php

namespace Tests\Feature\Rental\Etl;

use App\Modules\Rental\Etl\VariantImporter;
use App\Modules\Rental\Etl\VariantReconciler;
use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Suppliers\Models\StockSyncSupplier;
use App\Modules\Suppliers\PriceList\Source\FetchedFile;
use App\Modules\Suppliers\Sync\ApplyRun;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\Rental\FakeLegacyVariantSource;
use Tests\TestCase;
use ZipArchive;

/**
 * P-517: the reconciliation of `stock` does not hold a price-list application against the legacy, says
 * how many it left out and which run did it, and still goes red on a divergence the application did not
 * make. The application here is the real one (`ApplyRun`), not a hand-made trace.
 */
class VariantSyncSkipTest extends TestCase
{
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

    private function source(): FakeLegacyVariantSource
    {
        $category = CatalogueCategory::create(['sort' => 1, 'is_active' => true]);
        CatalogueProduct::create(['catalogue_category_id' => $category->id, 'slug' => 'p-100', 'is_rentable' => true, 'servicing_days' => 0, 'legacy_id' => 100]);

        $source = new FakeLegacyVariantSource;
        $source->addVariant(id: 1000, productId: 100, name: 'Стан: б/в', sku: 'A-1000', barcode: null, price: 3500.0, count: null);
        $source->addVariant(id: 1001, productId: 100, name: 'Стан: новий', sku: 'A-1001', barcode: '4743131038288', price: 5420.0, count: 100);
        $source->addVariant(id: 1002, productId: 100, name: 'Стан: новий 2', sku: 'A-1002', barcode: '4743131038289', price: 5420.0, count: 0);
        $source->addVariant(id: 1003, productId: 100, name: 'Стан: новий 3', sku: 'A-1003', barcode: '4743131038290', price: 5420.0, count: 7);
        $source->addSupplier(1, 'own', 'Власний склад', true);

        return $source;
    }

    private function apply(): void
    {
        $rows = [['4743131038288', 'a', 5420, 5], ['4743131038290', 'c', 5420, 9]];
        $sheet = '<?xml version="1.0"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData><row r="1"><c r="A1" t="inlineStr"><is><t>h</t></is></c></row>';
        foreach ($rows as $i => $row) {
            $n = $i + 2;
            $sheet .= '<row r="'.$n.'"><c r="A'.$n.'" t="inlineStr"><is><t>'.$row[0].'</t></is></c><c r="B'.$n.'" t="inlineStr"><is><t>'.$row[1].'</t></is></c><c r="C'.$n.'"><v>'.$row[2].'</v></c><c r="D'.$n.'"><v>'.$row[3].'</v></c></row>';
        }
        $sheet .= '</sheetData></worksheet>';
        $path = tempnam(sys_get_temp_dir(), 'p517').'.xlsx';
        $this->files[] = $path;
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="P" sheetId="1" r:id="rId1"/></sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/></Relationships>');
        $zip->addFromString('xl/worksheets/sheet1.xml', $sheet);
        $zip->close();

        $supplier = StockSyncSupplier::create([
            'code' => 'terra', 'name' => 'Terra', 'source_type' => 'folder', 'skip_rows' => 1,
            'column_map' => ['match' => 'barcode', 'match_target' => 'scanbarcode', 'barcode' => 0, 'name' => 1, 'price' => 2, 'quantity' => 3, 'quantity_mode' => 'number'],
            'brands' => ['Terra'], 'zero_missing' => false, 'used_update' => false,
        ]);
        $result = ApplyRun::of($supplier, new FetchedFile($path, 'p.xlsx'));
        $this->assertTrue($result->ok, $result->error);
        $this->assertSame(2, $result->written['stock']);
    }

    private function text(FakeLegacyVariantSource $source): array
    {
        $report = (new VariantReconciler($source))->run();

        return [$report->ok, implode("\n", $report->lines)];
    }

    public function test_without_any_application_all_are_reconciled_and_no_skip_is_mentioned(): void
    {
        $source = $this->source();
        (new VariantImporter($source))->import();

        [$ok, $text] = $this->text($source);

        $this->assertTrue($ok, $text);
        $this->assertStringContainsString('stock: звірено 4 із 4', $text);
        $this->assertStringNotContainsString('пропущено', $text);
    }

    public function test_what_the_application_set_is_skipped_and_the_number_is_named(): void
    {
        $source = $this->source();
        (new VariantImporter($source))->import();
        $this->apply();

        [$ok, $text] = $this->text($source);

        $this->assertTrue($ok, $text);
        $this->assertStringContainsString('stock: звірено 2 із 4, 2 пропущено — їх змінив прогін синхронізації #1 від '.date('d.m'), $text);
    }

    public function test_a_divergence_the_application_did_not_make_stays_red(): void
    {
        $source = $this->source();
        (new VariantImporter($source))->import();
        $this->apply();
        CatalogueProductVariant::where('legacy_id', 1002)->update(['stock' => 55]);

        [$ok, $text] = $this->text($source);
        $this->assertFalse($ok, 'a stock changed beside the sync is a mismatch, as before');
        $this->assertStringContainsString('розбіжність, legacy_id: 1002', $text);

        // And a variant the application set but which no longer holds its number is not excused either.
        CatalogueProductVariant::where('legacy_id', 1002)->update(['stock' => 0]);
        CatalogueProductVariant::where('legacy_id', 1001)->update(['stock' => 42]);
        [$ok, $text] = $this->text($source);
        $this->assertFalse($ok, $text);
        $this->assertStringContainsString('розбіжність, legacy_id: 1001', $text);
    }

    public function test_the_import_says_what_it_overwrote_of_the_syncs_work(): void
    {
        $source = $this->source();
        $importer = new VariantImporter($source);
        $this->assertSame(0, $importer->import()->syncedStocksOverwritten);
        $this->apply();

        $summary = $importer->import();

        $this->assertSame(2, $summary->syncedStocksOverwritten);
        $this->assertSame(100, CatalogueProductVariant::where('legacy_id', 1001)->value('stock'), 'and the legacy value did go back');
        $this->assertSame(0, $importer->import()->syncedStocksOverwritten, 'nothing left to overwrite the next time');
        [$ok, $text] = $this->text($source);
        $this->assertTrue($ok, $text);
        $this->assertStringContainsString('stock: звірено 4 із 4', $text, 'restored ones are compared again');
    }
}
