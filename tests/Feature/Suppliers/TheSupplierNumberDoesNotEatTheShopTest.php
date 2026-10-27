<?php

namespace Tests\Feature\Suppliers;

use App\Modules\Orders\Sale\NewForSale;
use App\Modules\Rental\Enums\AttributeStatus;
use App\Modules\Rental\Enums\AttributeValueType;
use App\Modules\Rental\Models\CatalogueAttribute;
use App\Modules\Rental\Models\CatalogueAttributeValue;
use App\Modules\Rental\Models\CatalogueAttributeValueOption;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Suppliers\Models\StockSyncRun;
use App\Modules\Suppliers\Models\StockSyncSupplier;
use App\Modules\Suppliers\Models\Supplier;
use App\Modules\Suppliers\PriceList\Source\FetchedFile;
use App\Modules\Suppliers\Sync\ApplyResult;
use App\Modules\Suppliers\Sync\ApplyRun;
use App\Modules\Suppliers\Sync\PreviewRun;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\Concerns\HoldsTheSuppliersStock;
use Tests\TestCase;
use ZipArchive;

/**
 * P-526. A profile used to write its number straight into `variants.stock`, which is the SUM of the
 * warehouses (`shop_product_skus.count`); the legacy wrote into ITS warehouse only, so the shop's part
 * («В магазине») was out of its reach. Now the number goes to the supplier's row and the total moves by
 * the difference. Every figure below is the card's own example where it has one: 2164 holds 976 in the
 * shop and nothing on the shelf, 1544 holds 10 000 and 10.
 */
class TheSupplierNumberDoesNotEatTheShopTest extends TestCase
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

        $path = tempnam(sys_get_temp_dir(), 'p526').'.xlsx';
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
        // P-526, narrowed by the server session: the run REFUSES a profile the catalogue does not know, so a
        // fixture must set the twin up as dev has it (all five profiles have one, measured 27.10). The refusal
        // itself is proved by the test at the end, which builds a profile without a twin on purpose.
        Supplier::firstOrCreate(['code' => $fields['code'] ?? 'terra'], ['name' => $fields['name'] ?? 'Terra Incognita', 'is_active' => true]);

        return StockSyncSupplier::firstOrCreate(['code' => $fields['code'] ?? 'terra'], array_merge([
            'name' => 'Terra Incognita',
            'source_type' => 'folder',
            'skip_rows' => 1,
            'column_map' => ['match' => 'barcode', 'match_target' => 'scanbarcode', 'barcode' => 0, 'name' => 1, 'price' => 2, 'quantity' => 3, 'quantity_mode' => 'number'],
            'brands' => ['Terra Incognita'],
            'zero_missing' => false,
            'used_update' => false,
        ], $fields));
    }

    private function variant(CatalogueProduct $product, ?string $barcode, int $stock, float $price = 1000, int $supplierPart = 0, string $code = 'terra'): CatalogueProductVariant
    {
        $variant = CatalogueProductVariant::create([
            'catalogue_product_id' => $product->id, 'condition' => 'new', 'barcode' => $barcode, 'price' => $price,
            'stock' => $stock, 'is_available' => true, 'sort' => 0,
        ]);
        if ($supplierPart > 0) {
            $this->supplierRow($variant, $supplierPart, $code);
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
            'catalogue_product_id' => $product->id, 'catalogue_attribute_id' => $attribute->id,
            'catalogue_attribute_value_option_id' => $option->id, 'sort' => 0,
        ]);
    }

    private const HEADER = ['Штрихкод', 'Назва', 'Ціна', 'Залишок'];

    /** @param  list<array<int, string|int|float>>  $rows */
    private function apply(array $rows, array $profile = []): ApplyResult
    {
        return ApplyRun::of($this->supplier($profile), $this->priceList(array_merge([self::HEADER], $rows)));
    }

    // ----- the card's first point: a smaller number from the supplier does not eat the shop's part -----

    public function test_a_smaller_number_from_the_supplier_leaves_the_shops_part_in_place(): void
    {
        // The shop holds 10 000 and the supplier 10: the total is the card's 1544.
        $variant = $this->variant($this->product('tent'), '4743131038288', stock: 10010, supplierPart: 10);

        $result = $this->apply([['4743131038288', 'Намет', 1000, 3]]);

        $this->assertTrue($result->ok, $result->error);
        $this->assertSame([10003, 3], $this->totalAndRow($variant), '10 000 of the shop + the supplier\'s new 3');
        $this->assertSame(['stock' => 0, 'price' => 0, 'used' => 0, 'zeroed' => 0], $result->drift());
        $this->assertSame(1, $result->written['stock']);

        $second = $this->apply([['4743131038288', 'Намет', 1000, 3]]);
        $this->assertSame(['stock' => 0, 'price' => 0, 'used' => 0, 'zeroed' => 0], $second->written, 'and the second pass has nothing to say');
        $this->assertSame([10003, 3], $this->totalAndRow($variant));
    }

    public function test_a_variant_with_no_supplier_row_keeps_its_stock_as_the_shops_and_gets_the_row(): void
    {
        // The card's 2164: 976 in the shop, nothing on the shelf, and no supplier row yet.
        $variant = $this->variant($this->product('tent'), '4743131038288', stock: 976);

        $this->apply([['4743131038288', 'Намет', 1000, 4]]);

        $this->assertSame([980, 4], $this->totalAndRow($variant));
        $row = DB::table('catalogue_variant_supplier_stocks')->where('catalogue_product_variant_id', $variant->id)->first();
        $this->assertNotNull($row->synced_at, 'the row says when the supplier last spoke');
    }

    public function test_the_number_the_supplier_raises_raises_the_total_by_the_difference(): void
    {
        $variant = $this->variant($this->product('tent'), '4743131038288', stock: 15, supplierPart: 5);

        $this->apply([['4743131038288', 'Намет', 1000, 9]]);

        $this->assertSame([19, 9], $this->totalAndRow($variant));
    }

    public function test_another_suppliers_row_on_the_same_variant_is_not_touched(): void
    {
        $variant = $this->variant($this->product('tent'), '4743131038288', stock: 17, supplierPart: 5);
        $this->supplierRow($variant, 4, 'gorgany');

        $this->apply([['4743131038288', 'Намет', 1000, 1]]);

        $this->assertSame([13, 1], $this->totalAndRow($variant));
        $this->assertSame([13, 4], $this->totalAndRow($variant, 'gorgany'), 'the other row stays: 8 of the shop + 4 + 1');
    }

    public function test_a_total_already_below_the_rows_is_not_made_negative_by_the_arithmetic(): void
    {
        // An old application wrote the total (3) under a row of 10: the rest is zero, not -7.
        $variant = $this->variant($this->product('tent'), '4743131038288', stock: 3, supplierPart: 10);

        $this->apply([['4743131038288', 'Намет', 1000, 4]]);

        $this->assertSame([4, 4], $this->totalAndRow($variant));
    }

    // ----- the second point: «not in the file = 0» is the supplier's part going to zero -----

    public function test_what_vanished_loses_the_suppliers_part_and_keeps_the_shops(): void
    {
        $ours = $this->product('terra-tent');
        $this->brandOf($ours, 'Terra Incognita');
        $this->variant($ours, '4743131038288', stock: 1, supplierPart: 1);
        $mixed = $this->variant($ours, '4743131000001', stock: 15, supplierPart: 5);
        $shopOnly = $this->variant($ours, '4743131000002', stock: 976);
        $gone = $this->variant($ours, '4743131000003', stock: 9, supplierPart: 9);

        $preview = PreviewRun::of($this->supplier(['zero_missing' => true]), $this->priceList([self::HEADER, ['4743131038288', 'Намет', 1000, 4]]), save: false);
        $result = ApplyRun::of($this->supplier(['zero_missing' => true]), $this->priceList([self::HEADER, ['4743131038288', 'Намет', 1000, 4]]));

        $this->assertSame([10, 0], $this->totalAndRow($mixed), 'the supplier s 5 left, the shop s 10 stayed');
        $this->assertSame([976, null], $this->totalAndRow($shopOnly), 'a variant the supplier never wrote a row for has nothing of its to zero');
        $this->assertSame([0, 0], $this->totalAndRow($gone));
        $this->assertSame(2, $result->written['zeroed'], 'counted: the two whose total really moved');
        $this->assertSame(2, $preview->counters['skus_zeroed'], 'and the dry run promised the same two');
        $this->assertSame(0, $result->drift()['zeroed']);

        $trace = DB::table('stock_sync_items')->where('stock_sync_run_id', $result->runId)->where('status', 'zeroed')->where('catalogue_product_variant_id', $mixed->id)->first();
        $this->assertSame([15, 10], [$trace->stock_from, $trace->stock_to], 'the trace says 15 -> 10, not 15 -> 0');
    }

    // ----- the third point: the storefront reads the total -----

    public function test_the_storefront_sees_the_sum_and_a_zero_from_the_supplier_does_not_close_the_button(): void
    {
        $product = $this->product('bn-tent');
        $variant = $this->variant($product, '4743131038288', stock: 976);
        $used = CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => 'used', 'price' => 600, 'is_available' => true, 'sort' => 0]);
        $buttonFor = fn (): bool => str_contains($this->get($this->at('/product/bn-tent/'))->assertOk()->getContent(), 'name="variant" value="'.$variant->id.'"');

        $this->assertTrue($buttonFor(), 'before the run: the shop holds 976');

        $this->apply([['4743131038288', 'Намет', 1000, 0]]);

        $this->assertSame([976, null], $this->totalAndRow($variant), 'the supplier said zero and wrote no row for a thing it never had');
        $this->assertTrue(NewForSale::isOffered($variant->fresh()), 'the gate reads the total, and the total is the shop s');
        $this->assertTrue($buttonFor(), 'and the page of the product still sells it');

        // The other way: with nothing in the shop, the supplier's zero is what closes the button (P-483 stays).
        $bare = $this->variant($product, '4743131000009', stock: 3, supplierPart: 3);
        $this->apply([['4743131000009', 'Інший', 1000, 0]]);
        $this->assertSame([0, 0], $this->totalAndRow($bare));
        $this->assertFalse(NewForSale::isOffered($bare->fresh()), 'zero closes the button');
        unset($used);
    }

    // ----- the neighbours -----

    public function test_the_stock_switch_off_touches_neither_the_total_nor_the_row(): void
    {
        $variant = $this->variant($this->product('tent'), '4743131038288', stock: 15, supplierPart: 5);

        $this->apply([['4743131038288', 'Намет', 1000, 9]], ['update_stock' => false]);

        $this->assertSame([15, 5], $this->totalAndRow($variant));
    }

    public function test_a_shared_key_variant_keeps_its_own_shop_part_too(): void
    {
        $tent = $this->product('tent');
        $a = $this->variant($tent, 'SHARED', stock: 110, supplierPart: 10);
        $b = $this->variant($tent, 'SHARED', stock: 7);

        $this->apply([['SHARED', 'Намет', 1000, 2]]);

        $this->assertSame([102, 2], $this->totalAndRow($a));
        $this->assertSame([9, 2], $this->totalAndRow($b));
    }

    public function test_a_preview_changes_nothing_and_creates_no_supplier_row(): void
    {
        $variant = $this->variant($this->product('tent'), '4743131038288', stock: 976);
        $report = PreviewRun::of($this->supplier(['code' => 'brand_new', 'name' => 'Brand New']), $this->priceList([self::HEADER, ['4743131038288', 'Намет', 1000, 4]]), save: false);

        $this->assertSame(1, $report->counters['skus_stock']);
        $this->assertSame([976, null], $this->totalAndRow($variant, 'brand_new'));
        // The twin is the fixture's (as on dev); what matters here is that a preview wrote no stock row at all.
        $this->assertSame(0, DB::table('catalogue_variant_supplier_stocks')->count());
    }

    /**
     * P-526, and the narrowest form of its deviation. The row this card writes is keyed by (variant, catalogue
     * supplier), so the two sides had to be linked - but the docblock of {@see StockSyncSupplier} says whether they
     * point at each other "is a decision, not a gap", so a run may not invent one. It therefore REFUSES BY NAME
     * rather than making a catalogue supplier of its own: the six suppliers of the catalogue (P-14) are reference
     * data, and someone's price list is not where they come from.
     */
    public function test_a_profile_the_catalogue_does_not_know_refuses_by_name_and_writes_nothing(): void
    {
        $variant = $this->variant($this->product('tent'), '4743131038288', stock: 976);

        $profile = StockSyncSupplier::create([
            'code' => 'brand_new', 'name' => 'Brand New', 'source_type' => 'folder', 'skip_rows' => 1,
            'column_map' => ['match' => 'barcode', 'match_target' => 'scanbarcode', 'barcode' => 0, 'name' => 1, 'price' => 2, 'quantity' => 3, 'quantity_mode' => 'number'],
            'brands' => ['Terra Incognita'], 'zero_missing' => false, 'used_update' => false,
        ]);
        $this->assertSame(0, Supplier::where('code', 'brand_new')->count(), 'no twin in the catalogue, on purpose');

        $result = ApplyRun::of($profile, $this->priceList([self::HEADER, ['4743131038288', 'Намет', 1000, 4]]));

        $this->assertFalse($result->ok);
        $this->assertStringContainsString('У каталозі немає постачальника з кодом «brand_new»', (string) $result->error);
        $this->assertSame(0, Supplier::where('code', 'brand_new')->count(), 'a run does not make the catalogue s suppliers');
        $this->assertSame([976, null], $this->totalAndRow($variant, 'brand_new'), 'the transaction rolled back: the catalogue is untouched');
        $this->assertSame('failed', StockSyncRun::latest('id')->first()->status->value);
    }
}
