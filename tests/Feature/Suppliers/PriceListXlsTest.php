<?php

namespace Tests\Feature\Suppliers;

use App\Modules\Suppliers\PriceList\PriceProfile;
use App\Modules\Suppliers\PriceList\PriceRows;
use App\Modules\Suppliers\PriceList\SheetReader;
use App\Modules\Suppliers\PriceList\XlsFile;
use App\Modules\Suppliers\PriceList\XlsxFile;
use Tests\TestCase;

/**
 * P-513: the 377 lines of {@see XlsFile} that the suite had never once executed.
 *
 * BIFF8 is not a format one can read «almost right»: an OLE2 container with a sector allocation
 * table, a stream of records inside it, strings in a shared `SST`, numbers in `RK`/`MULRK` with
 * four different encodings, text in cp1251. P-486 carried all of it over and said honestly that
 * nothing proved it, because a correct OLE2 container was nowhere to be had.
 *
 * The fixture is not made by us, and that is its whole point. `tests/Fixtures/Suppliers/`
 * holds the FIRST FOURTEEN ROWS of the real Travel Extreme price list, verbatim - a slice, not a
 * sample - written as .xlsx by openspout and converted to .xls by LibreOffice 24.2.7.2 with its
 * «MS Excel 97» filter. A container we wrote ourselves would be built by the same mind as the
 * reader, and both could be wrong in the same way and agree about it.
 *
 * So the test compares READER WITH READER rather than cells with our expectations: the same rows
 * out of .xls and out of .xlsx. What it does NOT prove is written in the card - a supplier's real
 * .xls comes out of Excel or 1C, which use records (MULRK among them) LibreOffice did not have to
 * write here. Proved: the reader is alive. Not proved: that it is complete.
 */
class PriceListXlsTest extends TestCase
{
    private function fixture(string $extension): string
    {
        return base_path('tests/Fixtures/Suppliers/travel-extreme-head.'.$extension);
    }

    /** The real profile of the file, as its own meta.json names it: key 2, name 3, barcode 5, price 9. */
    private function profile(int $priceColumn = 9, int $priceRound = 0): PriceProfile
    {
        return PriceProfile::fromArray([
            'column_map' => ['match' => 'vendor_code', 'vendor_code' => 2, 'name' => 3, 'barcode' => 5, 'price' => $priceColumn],
            'skip_rows' => 4,
            'price_round' => $priceRound,
        ]);
    }

    public function test_the_container_signature_picks_the_reader_not_the_extension(): void
    {
        $this->assertInstanceOf(XlsFile::class, SheetReader::open($this->fixture('xls')));
        $this->assertInstanceOf(XlsxFile::class, SheetReader::open($this->fixture('xlsx')));

        // Not «the name ends in .xls»: the file begins with the OLE2 magic, and that is what is read.
        // Suppliers send .xlsx named .xls and the other way round, which is why the order is this way.
        $this->assertSame("\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1", file_get_contents($this->fixture('xls'), false, null, 0, 8));
        $this->assertSame("PK\x03\x04", file_get_contents($this->fixture('xlsx'), false, null, 0, 4));
    }

    public function test_the_same_rows_come_out_of_biff8_and_out_of_the_zip(): void
    {
        $xls = SheetReader::open($this->fixture('xls'))->readSheet(0);
        $xlsx = SheetReader::open($this->fixture('xlsx'))->readSheet(0);

        $this->assertCount(14, $xlsx, 'the slice is fourteen rows: four the profile skips and ten items');
        $this->assertSame($xlsx, $xls, 'reader against reader - the strongest statement this fixture can make');
        $this->assertSame(10, max(array_map('count', $xls)), 'gaps are filled, so column 9 is column 9 in both');
        $this->assertSame(['Sheet1'], SheetReader::open($this->fixture('xls'))->sheetNames());
    }

    public function test_the_items_are_identical_and_the_cyrillic_is_whole(): void
    {
        $profile = $this->profile();
        $xls = PriceRows::of(SheetReader::open($this->fixture('xls'))->readSheet(0), $profile);
        $xlsx = PriceRows::of(SheetReader::open($this->fixture('xlsx'))->readSheet(0), $profile);

        $this->assertSame($xlsx, $xls);
        $this->assertCount(10, $xls, 'row 4 holds an article too, and the legacy skips it - skip_rows is 4');

        // cp1251 is where BIFF8 breaks most often, so the words are named, not counted. The first
        // key begins with a CYRILLIC Т, which is the very lookalike P-488 measured: `ТE-А0153`.
        $this->assertSame('ТE-А0153', $xls[0]['key']);
        $this->assertSame('TE Стяжка ЛИЖНА 140мм', $xls[0]['name']);
        $this->assertSame('TE Сумка для черевиків BEIGE', $xls[1]['name']);
        $this->assertSame('TE Чохол д борду RIDER 151, black + blue', $xls[3]['name']);
        $this->assertSame('4825935281517', $xls[3]['barcode'], 'a thirteen-digit barcode is not turned into 4.8259352815e+12');
        $this->assertSame(85.0, $xls[0]['price']);
        $this->assertSame(3650.0, $xls[3]['price']);

        // The long descriptions in column 4 run to 1 841 characters in this file, so they cross
        // BIFF8's CONTINUE records. Nothing in the profile reads them - but the rows above are
        // identical, which means those records were walked correctly to get to the next row.
        $this->assertGreaterThan(400, strlen(SheetReader::open($this->fixture('xls'))->readSheet(0)[7][4]));

        // Seven of the ten rows carry one article (P-486's own example), so aggregation leaves four.
        $this->assertSame(
            ['ТEА0153', 'TE05235', 'TE05236', 'TEА028'],
            array_keys(PriceRows::aggregate($xls))
        );
    }

    public function test_a_fractional_price_crosses_biff8_unchanged(): void
    {
        // The hryvnia column of this file has no fractional price at all (measured: 0 of 459 rows),
        // so the fraction is taken from a REAL column that has one - «Роздрібна USD», column 8 -
        // instead of being invented. Integers and fractions take different paths in BIFF8: an `RK`
        // record encodes a small integer one way and an IEEE double another.
        $profile = $this->profile(priceColumn: 8, priceRound: 2);
        $xls = PriceRows::of(SheetReader::open($this->fixture('xls'))->readSheet(0), $profile);
        $xlsx = PriceRows::of(SheetReader::open($this->fixture('xlsx'))->readSheet(0), $profile);

        $this->assertSame($xlsx, $xls);
        $this->assertSame([1.94, 31.04, 81.14], array_values(array_unique(array_column($xls, 'price'))));
        $this->assertSame('1.94', SheetReader::open($this->fixture('xls'))->readSheet(0)[4][8], 'and not 1.9400000001');
    }

    public function test_the_two_readers_disagree_about_outer_spaces_and_the_parser_settles_it(): void
    {
        // Measured on the WHOLE file (462 rows) on 27.10: two rows differ between the readers, both
        // in one cell, and both times it is an outer space. XlsFile trims every cell as it reads
        // (XlsFile.php:129), XlsxFile does not - and the legacy is asymmetric in exactly the same
        // place (shopStocksyncXls.class.php:142 against shopStocksyncXlsx.class.php). So this is a
        // faithful 1:1 port of a quirk, reported and not corrected (CLAUDE.md).
        //
        // It reaches no item, because the parser trims again, and THAT is what is asserted here:
        // the fixture has no padded cell to show it with (measured: 0 of 140).
        $rows = [[], [], [], [], ['', '', ' ТE-А0153 ', ' TE Стяжка ', '', '', '', '', '', ' 85 ']];
        $items = PriceRows::of($rows, $this->profile());

        $this->assertCount(1, $items);
        $this->assertSame('ТE-А0153', $items[0]['key'], 'the item never sees the spaces either reader may have kept');
        $this->assertSame('TE Стяжка', $items[0]['name']);
        $this->assertSame(85.0, $items[0]['price']);
    }
}
