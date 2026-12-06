<?php

namespace Tests\Feature\Suppliers;

use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Suppliers\Models\StockSyncItem;
use App\Modules\Suppliers\PriceList\PriceProfile;
use App\Modules\Suppliers\PriceList\PriceRows;
use App\Modules\Suppliers\PriceList\SheetReader;
use App\Modules\Suppliers\PriceList\XlsxFile;
use App\Modules\Suppliers\PriceList\YmlFile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use ZipArchive;

/**
 * P-486, docs/tasks/P-486-reading-a-suppliers-price-list.md. The cases are the LEGACY's own, from
 * `plugins/stocksync/tests/cases.php` (the column letters, the number normalization, the sparse row,
 * the flag quantity, the non-numeric price, the aggregation), plus the two the card asks for on top:
 * a column written as a LETTER reads the same as a column written as a NUMBER, and nothing is written
 * anywhere while a price list is read.
 *
 * The fixtures are built here, with PHP's own ZipArchive - the same way the legacy's `makeXlsx()` did
 * it - so the suite needs no file in the tree and no supplier.
 */
class PriceListReadingTest extends TestCase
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

    /** @param  list<array<int, string|int|float|null>>  $rows */
    private function xlsx(array $rows, string $sheetName = 'Прайс', ?string $secondSheet = null): string
    {
        $strings = [];
        $sheets = [];
        foreach ([$rows, $secondSheet === null ? null : [[$secondSheet]]] as $data) {
            if ($data === null) {
                continue;
            }
            $xml = '<?xml version="1.0" encoding="UTF-8"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>';
            foreach ($data as $rowIndex => $row) {
                $xml .= '<row r="'.($rowIndex + 1).'">';
                foreach ($row as $columnIndex => $value) {
                    if ($value === null || $value === '') {
                        continue;
                    }
                    $reference = self::letter($columnIndex).($rowIndex + 1);
                    if (is_int($value) || is_float($value)) {
                        $xml .= '<c r="'.$reference.'"><v>'.$value.'</v></c>';
                    } else {
                        $id = array_search($value, $strings, true);
                        if ($id === false) {
                            $strings[] = $value;
                            $id = count($strings) - 1;
                        }
                        $xml .= '<c r="'.$reference.'" t="s"><v>'.$id.'</v></c>';
                    }
                }
                $xml .= '</row>';
            }
            $sheets[] = $xml.'</sheetData></worksheet>';
        }

        $shared = '<?xml version="1.0" encoding="UTF-8"?><sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" count="'
            .count($strings).'" uniqueCount="'.count($strings).'">';
        foreach ($strings as $string) {
            $shared .= '<si><t>'.htmlspecialchars($string, ENT_QUOTES, 'UTF-8').'</t></si>';
        }
        $shared .= '</sst>';

        $names = $secondSheet === null ? [$sheetName] : [$sheetName, 'Другий'];
        $workbook = '<?xml version="1.0" encoding="UTF-8"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"'
            .' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>';
        $rels = '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">';
        $files = [];
        foreach ($names as $position => $name) {
            $number = $position + 1;
            $workbook .= '<sheet name="'.htmlspecialchars($name, ENT_QUOTES, 'UTF-8').'" sheetId="'.$number.'" r:id="rId'.$number.'"/>';
            $rels .= '<Relationship Id="rId'.$number.'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet"'
                .' Target="worksheets/sheet'.$number.'.xml"/>';
            $files['xl/worksheets/sheet'.$number.'.xml'] = $sheets[$position];
        }
        $workbook .= '</sheets></workbook>';
        $rels .= '</Relationships>';

        $path = tempnam(sys_get_temp_dir(), 'pricelist').'.xlsx';
        $this->files[] = $path;
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('xl/workbook.xml', $workbook);
        $zip->addFromString('xl/_rels/workbook.xml.rels', $rels);
        $zip->addFromString('xl/sharedStrings.xml', $shared);
        foreach ($files as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();

        return $path;
    }

    private static function letter(int $index): string
    {
        $letter = '';
        $index++;
        while ($index > 0) {
            $rest = ($index - 1) % 26;
            $letter = chr(65 + $rest).$letter;
            $index = (int) (($index - $rest - 1) / 26);
        }

        return $letter;
    }

    private function yml(string $body): string
    {
        $path = tempnam(sys_get_temp_dir(), 'pricelist').'.yml';
        $this->files[] = $path;
        file_put_contents($path, '<?xml version="1.0" encoding="UTF-8"?><yml_catalog><shop><offers>'.$body.'</offers></shop></yml_catalog>');

        return $path;
    }

    /** @param  array<string, mixed>  $map */
    private function profile(array $map, int $skipRows = 0, float $multiplier = 1.0, int $defaultQuantity = 0, int $sheet = 0): PriceProfile
    {
        return PriceProfile::fromArray([
            'column_map' => $map,
            'skip_rows' => $skipRows,
            'sheet_index' => $sheet,
            'price_multiplier' => $multiplier,
            'default_quantity' => $defaultQuantity,
        ]);
    }

    /**
     * P-661, a theclimb-like file (Horoshop): the «Наличие» column holds TWO phrases and both of them are
     * non-empty words. Read end to end - a real .xlsx through the reader and then the rows through the
     * profile - because that is where the bug lived: the file opened perfectly and every line of it read
     * as «there is».
     */
    public function test_a_file_whose_availability_is_two_phrases_reads_by_the_phrase(): void
    {
        $path = $this->xlsx([
            ['Артикул', 'Назва', 'Ціна', 'Наличие'],
            ['4743131038288', 'Намет Marmot', 12500, 'В наявності'],
            ['4743131038289', 'Рюкзак Osprey', 8400, 'Немає в наявності'],
            ['4743131038290', 'Карімат Sea to Summit', 3900, 'В наявності'],
            ['4743131038291', 'Ліхтар Petzl', 2100, ''],
        ]);

        $profile = $this->profile(
            ['match' => 'barcode', 'barcode' => 0, 'name' => 1, 'price' => 2, 'quantity' => 3,
                'quantity_mode' => 'marker', 'stock_markers' => 'В наявності'],
            skipRows: 1,
            defaultQuantity: 5,
        );
        $items = PriceRows::of(SheetReader::open($path)->readSheet(0), $profile);

        $this->assertSame([5, 0, 5, 0], array_column($items, 'quantity'),
            '«Немає в наявності» is a non-empty cell that means nought, and the flag mode cannot tell it from the other');
        $this->assertSame(12500.0, $items[0]['price'], 'nothing else about the row changed');
        $this->assertSame('Намет Marmot', $items[0]['name']);
    }

    public function test_a_column_is_a_number_or_a_letter_and_a_barcode_keeps_its_digits(): void
    {
        $this->assertSame(0, XlsxFile::columnToIndex('A1'));
        $this->assertSame(3, XlsxFile::columnToIndex('D12'));
        $this->assertSame(27, XlsxFile::columnToIndex('AB7'));
        $this->assertSame(3, XlsxFile::normalizeColumn('D'), 'a letter becomes an index');
        $this->assertSame(3, XlsxFile::normalizeColumn('3'), 'a numeric string stays an index');
        $this->assertSame(3, XlsxFile::normalizeColumn(3), 'a number stays an index');
        $this->assertNull(XlsxFile::normalizeColumn(''), 'empty means "there is no such column"');
        $this->assertSame('4743131038288', XlsxFile::normalizeNumber('4743131038288'), 'a barcode loses no digit');
        $this->assertSame('1234', XlsxFile::normalizeNumber('1234.0000001'), "Excel's machine tail is dropped");
        $this->assertSame('12.5', XlsxFile::normalizeNumber('12.5'), 'a fractional price stays fractional');
    }

    public function test_a_real_xlsx_reads_into_rows_and_a_missing_cell_shifts_nothing(): void
    {
        $path = $this->xlsx([
            ['Артикул', 'Назва', 'Ціна', 'Залишок'],
            ['4743131038288', 'Намет Tramp', 2500, 3],
            ['TE-1024', 'Пальник Fire-Maple', 899.5, 0],
        ]);

        $sheet = SheetReader::open($path);
        $this->assertInstanceOf(XlsxFile::class, $sheet, 'the signature picks the reader, not the extension');
        $this->assertSame(['Прайс'], $sheet->sheetNames(), 'the name comes from workbook.xml');

        $rows = $sheet->readSheet(0);
        $this->assertCount(3, $rows);
        $this->assertSame('Артикул', $rows[0][0]);
        $this->assertSame('4743131038288', $rows[1][0], 'the barcode comes out of the shared strings whole');
        $this->assertSame('2500', $rows[1][2]);
        $this->assertSame('899.5', $rows[2][2], 'a fractional price is not rounded by the reader');

        $sparse = SheetReader::open($this->xlsx([['A', null, 'C']]))->readSheet(0);
        $this->assertSame('', $sparse[0][1], 'a skipped cell becomes an empty string, not a shift of the columns');
        $this->assertSame('C', $sparse[0][2], 'and the column after it stays where it is');
    }

    public function test_both_spellings_of_a_column_read_the_same_price_list(): void
    {
        $path = $this->xlsx([
            ['Штрихкод', 'Назва', 'Ціна', 'Залишок'],
            ['4743131038288', 'Намет Tramp', 2500, 3],
        ]);
        $rows = SheetReader::open($path)->readSheet(0);

        $byNumber = PriceRows::of($rows, $this->profile(['match' => 'barcode', 'barcode' => 0, 'name' => 1, 'price' => 2, 'quantity' => 3], skipRows: 1));
        $byLetter = PriceRows::of($rows, $this->profile(['match' => 'barcode', 'barcode' => 'A', 'name' => 'B', 'price' => 'C', 'quantity' => 'D'], skipRows: 1));

        $this->assertSame($byNumber, $byLetter, 'A B C D and 0 1 2 3 are the same layout');
        $this->assertSame('4743131038288', $byNumber[0]['match_key']);
        $this->assertSame(2500.0, $byNumber[0]['price']);
        $this->assertSame(3, $byNumber[0]['quantity']);
    }

    public function test_the_profile_chooses_the_sheet_and_skips_the_head(): void
    {
        $path = $this->xlsx([
            ['Відомість залишків'],
            [],
            ['Штрихкод', 'Ціна'],
            ['4743131038288', 2500],
        ], secondSheet: 'не цей аркуш');

        $sheet = SheetReader::open($path);
        $this->assertSame(['Прайс', 'Другий'], $sheet->sheetNames());

        $items = PriceRows::of($sheet->readSheet(0), $this->profile(['match' => 'barcode', 'barcode' => 0, 'price' => 1], skipRows: 3));
        $this->assertCount(1, $items, 'three rows of the head are not items');
        $this->assertSame(4, $items[0]['row_number'], "the row number is Excel's own");

        $second = PriceRows::of($sheet->readSheet(1), $this->profile(['match' => 'barcode', 'barcode' => 0, 'price' => 1]));
        $this->assertSame([], $second, 'the other sheet holds no price list, and the profile names which one to read');
    }

    /**
     * The legacy's own case, numbers included: the flag quantity, the barcode key, the row with a
     * non-numeric price thrown away, and the price rounded to the nearest hryvnia.
     */
    public function test_the_rows_become_items_by_the_legacys_rules(): void
    {
        $profile = $this->profile(
            ['match' => 'barcode', 'quantity_mode' => 'flag', 'barcode' => 4, 'brand' => 5, 'name' => 7, 'price_opt' => 9, 'price' => 11, 'quantity' => 12],
            skipRows: 1,
            defaultQuantity: 50,
        );
        $rows = [
            array_fill(0, 13, 'шапка'),
            ['', '', '', '', '4743131038288', 'Tramp', '', 'Намет Lite', '', 1200, '', 2400, 'є'],
            ['', '', '', '', '4743131038289', 'Sol', '', 'Килимок', '', 300, '', 600, ''],
            ['', '', '', '', '4743131038290', 'Tramp', '', 'Без ціни', '', 100, '', 'договірна', 'є'],
            ['', '', '', '', '4743131038291', 'Tramp', '', 'Дробова', '', 900, '', '1815.46', 'є'],
        ];

        $items = PriceRows::of($rows, $profile);

        $this->assertCount(3, $items, 'a row with a non-numeric price is dropped, as in the legacy');
        $this->assertSame('4743131038288', $items[0]['match_key'], 'the barcode is the key');
        $this->assertSame(2400.0, $items[0]['price'], 'the price comes from the column the profile names');
        $this->assertSame(1200.0, $items[0]['price_opt']);
        $this->assertSame('Tramp', $items[0]['brand']);
        $this->assertSame(2, $items[0]['row_number']);
        $this->assertSame(50, $items[0]['quantity'], 'a mark of availability becomes the constant quantity');
        $this->assertSame(0, $items[1]['quantity'], 'an empty mark means none');
        $this->assertSame(1815.0, $items[2]['price'], '1815.46 becomes 1815: the price is official, in whole hryvnias');
    }

    public function test_the_price_is_multiplied_by_the_suppliers_coefficient(): void
    {
        $rows = [['EL-1', '4743131000001', 'Elan', '', 'Лижі Elan', '', 'червоний', '170', 90, 100, '', 4]];
        $profile = $this->profile(
            ['match' => 'barcode', 'vendor_code' => 0, 'barcode' => 1, 'brand' => 2, 'name' => 4, 'color' => 6, 'size' => 7, 'price_opt' => 8, 'price' => 9, 'quantity' => 11],
            multiplier: 32.0,
        );

        $items = PriceRows::of($rows, $profile);

        $this->assertSame(3200.0, $items[0]['price'], '100 × 32 - the supplier sends its own price, not ours');
        $this->assertSame(4, $items[0]['quantity'], 'the quantity is read as a number from its column');
        $this->assertSame('170', $items[0]['size']);
        $this->assertSame('червоний', $items[0]['color']);
    }

    public function test_rows_with_one_key_become_one_item(): void
    {
        $aggregated = PriceRows::aggregate([
            ['match_key' => 'A1', 'quantity' => 2, 'price' => 100.0, 'price_opt' => 50.0, 'row_number' => 1],
            ['match_key' => 'A1', 'quantity' => 3, 'price' => 120.0, 'price_opt' => 60.0, 'row_number' => 2],
            ['match_key' => 'B2', 'quantity' => 1, 'price' => 10.0, 'price_opt' => 5.0, 'row_number' => 3],
        ]);

        $this->assertCount(2, $aggregated, 'the same article is one item');
        $this->assertSame(5, $aggregated['A1']['quantity'], 'the quantity adds up');
        $this->assertSame(120.0, $aggregated['A1']['price'], 'the price is the last non-zero one');
        $this->assertSame(1, $aggregated['A1']['row_number'], 'and the item keeps the row it was first seen in');
    }

    public function test_one_article_written_two_ways_is_one_key(): void
    {
        $rows = [
            ['FMC 212M', 1200],
            ['fmc-212 m', 800],
            ['4743131038288.0', 300],
        ];
        $items = PriceRows::of($rows, $this->profile(['match' => 'vendor_code', 'vendor_code' => 0, 'price' => 1]));
        $aggregated = PriceRows::aggregate($items);

        $this->assertSame(['FMC212M', 'FMC212M', '4743131038288'], array_column($items, 'match_key'));
        $this->assertSame(['FMC 212M', 'fmc-212 m', '4743131038288.0'], array_column($items, 'key'), 'the value from the file is never changed');
        $this->assertCount(2, $aggregated);
    }

    public function test_a_yml_price_list_reads_as_rows_too(): void
    {
        $path = $this->yml(
            '<offer id="TRT-081" available="true"><name>Намет Tramp Lite</name><price>2500</price>'
            .'<quantity_in_stock>4</quantity_in_stock><vendor>Tramp</vendor>'
            .'<param name="Колір">хакі</param><param name="Розмір">L</param></offer>'
            .'<offer id="TRT-082"><name>Килимок</name><price>300</price><vendorCode>SOL-5</vendorCode>'
            .'<param name="штрихкод">4743131038288</param></offer>'
        );

        $sheet = SheetReader::open($path);
        $this->assertInstanceOf(YmlFile::class, $sheet);
        $this->assertSame(['YML'], $sheet->sheetNames());

        $rows = $sheet->readSheet();
        $this->assertCount(2, $rows);
        $this->assertSame(['TRT-081', 'Намет Tramp Lite', '2500', 'TRT-081', '4', 'true', 'Tramp', 'хакі', 'L', ''], $rows[0]);
        $this->assertSame('SOL-5', $rows[1][3], 'the vendor code, when the offer has one');
        $this->assertSame('4743131038288', $rows[1][9], 'a barcode param lands in the barcode column');

        // The YML columns are fixed, so the profile maps them like any other sheet (the legacy's Tramp: by article).
        $items = PriceRows::of($rows, $this->profile(['match' => 'vendor_code', 'vendor_code' => 3, 'name' => 1, 'price' => 2, 'quantity' => 4]));
        $this->assertSame(['TRT081', 'SOL5'], array_column($items, 'match_key'));
        $this->assertSame([4, 0], array_column($items, 'quantity'));
    }

    public function test_the_same_file_reads_the_same_without_the_zip_extension(): void
    {
        $path = $this->xlsx([
            ['Штрихкод', 'Назва', 'Ціна'],
            ['4743131038288', 'Намет Tramp', 2500],
        ]);

        $native = (new XlsxFile($path))->readSheet(0);
        $byHand = XlsxFile::withoutZipExtension($path);

        $this->assertSame(['Прайс'], $byHand->sheetNames(), 'our own zip reader finds the workbook');
        $this->assertSame($native, $byHand->readSheet(0), 'and gives the very same rows');
    }

    public function test_reading_a_price_list_writes_nothing(): void
    {
        $before = [CatalogueProduct::count(), CatalogueProductVariant::count(), StockSyncItem::count()];

        $path = $this->xlsx([
            ['Штрихкод', 'Ціна', 'Залишок'],
            ['4743131038288', 2500, 3],
        ]);
        $items = PriceRows::of(SheetReader::open($path)->readSheet(0), $this->profile(['match' => 'barcode', 'barcode' => 0, 'price' => 1, 'quantity' => 2], skipRows: 1));

        $this->assertCount(1, $items, 'the price list was really read');
        $this->assertSame($before, [CatalogueProduct::count(), CatalogueProductVariant::count(), StockSyncItem::count()], 'and nothing was written: matching is P-488, writing is P-490');
    }
}
