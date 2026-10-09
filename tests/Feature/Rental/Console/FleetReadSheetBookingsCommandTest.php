<?php

namespace Tests\Feature\Rental\Console;

use App\Modules\Rental\Fleet\Sheet\SheetBookingStripsReader;
use App\Modules\Rental\Fleet\Sheet\SheetStripsReconciler;
use App\Modules\Rental\Models\CatalogueProduct;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Options;
use OpenSpout\Writer\XLSX\Writer;
use Tests\TestCase;

/**
 * P-144: `rental:fleet:read-sheet-bookings`. Fixtures are written with the openspout writer into
 * a temporary directory. Notes in the fixtures are made-up strings that look like a person and a
 * phone; the tests assert they appear NOWHERE in what the command writes or prints.
 */
class FleetReadSheetBookingsCommandTest extends TestCase
{
    use RefreshDatabase;

    private const PHONE = '0501234567';

    private const PHONE_FORMATTED = '+380 (50) 765-43-21';

    private const PERSON = 'Тарас Шевченко';

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/p144-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
        file_put_contents($this->dir.'/map.tsv', "sheet\tmodel\tproduct_id\tcandidate\n");
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir.'/*') ?: [] as $f) {
            unlink($f);
        }
        rmdir($this->dir);
        parent::tearDown();
    }

    /**
     * @param  array<string,list<list<mixed>>>  $sheets  a cell may be ['v' => value, 'fill' => 'FF9900']
     * @param  array<string,list<array{0:int,1:int,2:int,3:int}>>  $merges  sheet => [col0, row, col1, row] (row 1-based)
     */
    private function xlsx(array $sheets, array $merges = [], string $name = 'sheet.xlsx'): string
    {
        $path = $this->dir.'/'.$name;
        $options = new Options;
        $i = 0;
        foreach ($sheets as $title => $_) {
            foreach ($merges[$title] ?? [] as [$c1, $r1, $c2, $r2]) {
                $options->mergeCells($c1, $r1, $c2, $r2, $i);
            }
            $i++;
        }
        $w = new Writer($options);
        $w->openToFile($path);
        $first = true;
        foreach ($sheets as $title => $rows) {
            $sheet = $first ? $w->getCurrentSheet() : $w->addNewSheetAndMakeItCurrent();
            $first = false;
            $sheet->setName($title);
            foreach ($rows as $r) {
                $w->addRow(new Row(array_map(function ($v) {
                    if (is_array($v)) {
                        return Cell::fromValue($v['v'] ?? null, (new Style)->setBackgroundColor($v['fill']));
                    }

                    return Cell::fromValue($v);
                }, $r)));
            }
        }
        $w->close();

        return $path;
    }

    /**
     * One monthly block in the owner's layout: marker, year, "Кол-во", month + model names, day rows.
     *
     * @param  array<string,int>  $models  name => units, laid out from column B
     * @param  array<int,array<int,mixed>>  $cells  day => [column index (A = 0) => value]
     * @return list<list<mixed>>
     */
    private function block(int $year, string $month, array $models, array $cells = [], int $days = 31, int $firstDay = 1): array
    {
        $qty = ['Кол-во'];
        $names = [$month];
        foreach ($models as $name => $units) {
            for ($i = 1; $i <= $units; $i++) {
                $names[] = $i === 1 ? $name : null;
                $qty[] = $i;
            }
        }
        $width = count($qty);
        $rows = [['Общее кол-во'], [$year], $qty, $names];
        for ($d = $firstDay; $d <= $days; $d++) {
            $row = array_fill(0, $width, null);
            $row[0] = $d;
            foreach ($cells[$d] ?? [] as $c => $v) {
                $row[$c] = $v;
            }
            for ($i = 0, $max = max(array_keys($row)); $i <= $max; $i++) {
                $row[$i] ??= null; // no holes: a ragged row would shift columns
            }
            ksort($row);
            $rows[] = $row;
        }

        return $rows;
    }

    /** @return array{0:int,1:string,2:string,3:string} exit code, strips TSV, unread TSV, console output */
    private function readOut(string $file, array $extra = [], string $name = 'out'): array
    {
        $out = $this->dir.'/'.$name.'.tsv';
        $code = Artisan::call('rental:fleet:read-sheet-bookings', ['file' => $file, '--output' => $out, '--map' => $this->dir.'/map.tsv', '--today' => '2024-05-15'] + $extra);
        $unread = $this->dir.'/'.$name.'-unread.tsv';

        return [$code, is_file($out) ? file_get_contents($out) : '', is_file($unread) ? file_get_contents($unread) : '', Artisan::output()];
    }

    private function stripLines(string $tsv): array
    {
        return array_slice(explode("\n", rtrim($tsv, "\n")), 1);
    }

    private function twoMonths(): string
    {
        $may = $this->block(2024, 'Май', ['Alfa 3' => 2, 'Bravo 2' => 1], [
            3 => [1 => 'з'], 6 => [1 => 'С'],
            10 => [2 => 'УБ'], 11 => [2 => 'НП'], 14 => [2 => 'С'],
            20 => [3 => 'ОБ'],
            30 => [1 => 'З'],
        ]);
        $june = $this->block(2024, 'Июнь', ['Alfa 3' => 2, 'Bravo 2' => 1], [2 => [1 => 'С']], 30);

        return $this->xlsx(['Палатки' => array_merge($may, $june)]);
    }

    public function test_it_reads_day_cells_into_strips(): void
    {
        [$code, $strips] = $this->readOut($this->twoMonths());

        $this->assertSame(0, $code);
        $this->assertSame(
            "sheet\tblock\tmodel\tunit\tcolumn\tfrom\tto\tcodes\tclosed\tdb\n".
            "Палатки\t2024-05\tAlfa 3\t1\tB\t2024-05-03\t2024-05-06\tЗ>С\tyes\tunmapped\n".
            "Палатки\t2024-05\tAlfa 3\t1\tB\t2024-05-30\t2024-06-02\tЗ>С\tyes\tunmapped\n".
            "Палатки\t2024-05\tAlfa 3\t2\tC\t2024-05-10\t2024-05-14\tУБ>НП>С\tyes\tunmapped\n".
            "Палатки\t2024-05\tBravo 2\t1\tD\t2024-05-20\t2024-05-20\tОБ\tno\tunmapped\n",
            $strips
        );
    }

    public function test_a_strip_does_not_cross_a_month_the_sheet_has_no_block_for(): void
    {
        $may = $this->block(2024, 'Май', ['Alfa 3' => 1], [30 => [1 => 'З']]);
        $july = $this->block(2024, 'Июль', ['Alfa 3' => 1], [2 => [1 => 'С']]);

        [, $strips, $unread] = $this->readOut($this->xlsx(['Палатки' => array_merge($may, $july)]));

        $this->assertSame(["Палатки\t2024-05\tAlfa 3\t1\tB\t2024-05-30\t2024-05-30\tЗ\tno\tunmapped"], $this->stripLines($strips));
        $this->assertStringContainsString("Палатки\t2024-07\tcloser-without-opener\tB\t2\t2\t1\t", $unread);
    }

    public function test_a_lower_or_equal_rung_opens_a_new_strip_and_leaves_the_old_one_unclosed(): void
    {
        $rows = $this->block(2024, 'Май', ['Alfa 3' => 1], [1 => [1 => 'З'], 4 => [1 => 'З'], 6 => [1 => 'С'], 8 => [1 => 'УБ'], 9 => [1 => 'ОБ'], 10 => [1 => 'З'], 12 => [1 => 'С']]);

        [, $strips] = $this->readOut($this->xlsx(['Палатки' => $rows]));

        $this->assertSame([
            "Палатки\t2024-05\tAlfa 3\t1\tB\t2024-05-01\t2024-05-01\tЗ\tno\tunmapped",
            "Палатки\t2024-05\tAlfa 3\t1\tB\t2024-05-04\t2024-05-06\tЗ>С\tyes\tunmapped",
            "Палатки\t2024-05\tAlfa 3\t1\tB\t2024-05-08\t2024-05-12\tУБ>ОБ>З>С\tyes\tunmapped",
        ], $this->stripLines($strips));
    }

    public function test_notes_never_reach_the_output_but_the_strip_is_still_recorded(): void
    {
        $rows = $this->block(2024, 'Май', ['Alfa 3' => 1, 'Bravo 2' => 1], [
            3 => [1 => 'З', 2 => self::PHONE],
            4 => [1 => self::PERSON, 2 => self::PHONE_FORMATTED],
            5 => [1 => 'З '.self::PHONE],
            6 => [1 => 'С', 2 => self::PERSON.' '.self::PHONE],
        ]);
        $file = $this->xlsx(['Палатки' => $rows]);

        [$code, $strips, $unread, $console] = $this->readOut($file);

        $this->assertSame(0, $code);
        $this->assertSame(["Палатки\t2024-05\tAlfa 3\t1\tB\t2024-05-03\t2024-05-06\tЗ>С\tyes\tunmapped"], $this->stripLines($strips));
        foreach ([$strips, $unread, $console] as $text) {
            foreach (['0501234567', '501234567', '1234567', '765-43-21', '7654321', 'Тарас', 'Шевченко', '+380'] as $needle) {
                $this->assertStringNotContainsString($needle, $text, "'{$needle}' leaked");
            }
        }
        $this->assertStringContainsString("Палатки\t2024-05\ttext-not-a-code\tB\t4\t5\t2\t", $unread);
        $this->assertStringContainsString("Палатки\t2024-05\tnumber-not-a-code\tC\t3\t3\t1\t", $unread);
    }

    public function test_the_unread_list_names_coordinates_and_classes_only(): void
    {
        $rows = $this->block(2024, 'Май', ['Alfa 3' => 2, 'Bravo 2' => 1], [
            2 => [1 => 'C'],                 // Latin look-alike of С
            3 => [1 => 'О'],                 // a letter that is not in the legend
            4 => [1 => 'щось довге'],        // text
            5 => [1 => 777],                 // a number
            6 => [2 => 'З', 5 => 'З'],       // column 5 belongs to no model
            7 => [3 => 'ґ'],
            8 => [3 => 'ґ'],                 // two days in a row in the same column become one run
        ]);
        $rows[0][] = null; // keep rows ragged: nothing may depend on width
        $file = $this->xlsx(['Палатки' => $rows]);

        [, , $unread] = $this->readOut($file);

        $this->assertSame([
            "sheet\tblock\treason\tcolumn\tday_from\tday_to\tcells\tdetail",
            "Палатки\t2024-05\tcode-column-without-model\tF\t6\t6\t1\t",
            "Палатки\t2024-05\tlatin-lookalike-of-a-code\tB\t2\t2\t1\t",
            "Палатки\t2024-05\tnumber-not-a-code\tB\t5\t5\t1\t",
            "Палатки\t2024-05\tshort-token-outside-legend\tB\t3\t3\t1\t",
            "Палатки\t2024-05\tshort-token-outside-legend\tD\t7\t8\t2\t",
            "Палатки\t2024-05\ttext-not-a-code\tB\t4\t4\t1\t",
        ], explode("\n", rtrim($unread, "\n")));
        foreach (['щось', 'довге', '777', 'ґ'] as $needle) {
            $this->assertStringNotContainsString($needle, $unread);
        }
    }

    public function test_a_lookalike_is_not_counted_as_a_code(): void
    {
        $rows = $this->block(2024, 'Май', ['Alfa 3' => 1], [1 => [1 => 'З'], 3 => [1 => 'C']]);

        [, $strips] = $this->readOut($this->xlsx(['Палатки' => $rows]));

        $this->assertSame(["Палатки\t2024-05\tAlfa 3\t1\tB\t2024-05-01\t2024-05-01\tЗ\tno\tunmapped"], $this->stripLines($strips));
    }

    public function test_coloured_days_no_code_explains_are_named_and_covered_ones_are_not(): void
    {
        $rows = $this->block(2024, 'Май', ['Alfa 3' => 1, 'Bravo 2' => 1], [
            2 => [1 => 'З'],
            3 => [1 => ['v' => null, 'fill' => 'FF9900']],   // inside the strip: explained
            4 => [1 => 'С'],
            9 => [2 => ['v' => null, 'fill' => 'FF3300']],   // coloured, nothing explains it
            10 => [2 => ['v' => null, 'fill' => 'FF3300']],
            12 => [2 => ['v' => null, 'fill' => 'FFFFFF']],  // white is no colour
        ]);

        [, $strips, $unread] = $this->readOut($this->xlsx(['Палатки' => $rows]));

        $this->assertCount(1, $this->stripLines($strips));
        $this->assertSame(
            "sheet\tblock\treason\tcolumn\tday_from\tday_to\tcells\tdetail\n".
            "Палатки\t2024-05\tcolour-without-code\tC\t9\t10\t2\tFFFF3300\n",
            $unread
        );
    }

    /**
     * P-164: the owner's rule, "a coloured cell means the item is not offered that day". The kind is
     * unknown without a code, so `codes` stays empty; nothing is guessed.
     */
    public function test_with_colour_strips_a_coloured_run_without_code_is_a_strip_of_unknown_kind(): void
    {
        $rows = $this->block(2024, 'Май', ['Alfa 3' => 1, 'Bravo 2' => 1], [
            2 => [1 => 'З'],
            3 => [1 => ['v' => null, 'fill' => 'FF9900']],   // inside the code strip: explained, no second strip
            4 => [1 => 'С'],
            9 => [2 => ['v' => null, 'fill' => 'FF3300']],
            10 => [2 => ['v' => null, 'fill' => 'FF3300']],
            11 => [2 => ['v' => null, 'fill' => '00AA00']],  // another colour: another strip
            12 => [2 => ['v' => null, 'fill' => 'FFFFFF']],  // white is no colour
        ]);

        [, $strips, $unread] = $this->readOut($this->xlsx(['Палатки' => $rows]), ['--colour-strips' => true]);

        $this->assertSame([
            "Палатки\t2024-05\tAlfa 3\t1\tB\t2024-05-02\t2024-05-04\tЗ>С\tyes\tunmapped",
            "Палатки\t2024-05\tBravo 2\t1\tC\t2024-05-09\t2024-05-10\t\tno\tunmapped",
            "Палатки\t2024-05\tBravo 2\t1\tC\t2024-05-11\t2024-05-11\t\tno\tunmapped",
        ], $this->stripLines($strips));
        $this->assertStringNotContainsString('colour-without-code', $unread);
    }

    public function test_without_the_switch_the_same_colour_stays_unread_and_adds_no_strip(): void
    {
        $rows = $this->block(2024, 'Май', ['Alfa 3' => 1], [9 => [1 => ['v' => null, 'fill' => 'FF3300']]]);

        [, $strips, $unread] = $this->readOut($this->xlsx(['Палатки' => $rows]));

        $this->assertSame([], array_filter($this->stripLines($strips)));
        $this->assertStringContainsString('colour-without-code', $unread);
    }

    private function column(int $day, int $from, int $to, string $fill): array
    {
        $out = [];
        for ($c = $from; $c <= $to; $c++) {
            $out[$c] = ['v' => null, 'fill' => $fill];
        }

        return [$day => $out];
    }

    /**
     * P-164 (owner, 2026-10-09): one day filled across the sheet is the manager's mark of the day the
     * point stopped working. Threshold: >= 10 one-day strips of unknown kind in one block on one day AND
     * >= 80% of its unit columns. A real run next to it, and a run of another colour that merely touches
     * the day, stay strips; the mark is named by coordinate.
     */
    public function test_a_whole_sheet_filled_on_one_day_is_an_edge_mark_not_occupancy(): void
    {
        $cells = $this->column(5, 1, 11, 'CCFF33');                                  // 11 of 12 units on the 5th
        $cells[9] = [12 => ['v' => null, 'fill' => 'FF3300']];                         // a real run in the 12th unit
        $cells[10] = [12 => ['v' => null, 'fill' => 'FF3300']];
        $cells[4] = [12 => ['v' => null, 'fill' => '00AA00']];                         // touches the marked day, other colour
        $cells[5][12] = ['v' => null, 'fill' => '00AA00'];
        $rows = $this->block(2024, 'Май', ['Alfa 3' => 12], $cells);

        [, $strips, $unread, $console] = $this->readOut($this->xlsx(['Палатки' => $rows]), ['--colour-strips' => true]);

        $this->assertSame([
            "Палатки\t2024-05\tAlfa 3\t12\tM\t2024-05-04\t2024-05-05\t\tno\tunmapped",
            "Палатки\t2024-05\tAlfa 3\t12\tM\t2024-05-09\t2024-05-10\t\tno\tunmapped",
        ], $this->stripLines($strips));
        $this->assertStringContainsString("Палатки\t2024-05\tcolour-marks-the-sheet-edge\t\t5\t5\t1\tone-day strips=11 of units=12", $unread);
        $this->assertStringContainsString('unknown (colour only): 2', $console);
    }

    public function test_a_one_day_fill_below_the_threshold_stays_occupancy(): void
    {
        // 9 of 12 units = 75% < 80%
        [, $few] = $this->readOut($this->xlsx(['Палатки' => $this->block(2024, 'Май', ['Alfa 3' => 12], $this->column(5, 1, 9, 'CCFF33'))]), ['--colour-strips' => true], 'few');
        $this->assertCount(9, array_filter($this->stripLines($few)));

        // 9 of 9 units = 100%, but under the absolute minimum of 10
        [, $small, $unread] = $this->readOut($this->xlsx(['Палатки' => $this->block(2024, 'Май', ['Alfa 3' => 9], $this->column(5, 1, 9, 'CCFF33'))]), ['--colour-strips' => true], 'small');
        $this->assertCount(9, array_filter($this->stripLines($small)));
        $this->assertStringNotContainsString('colour-marks-the-sheet-edge', $unread);
    }

    public function test_a_one_day_fill_with_a_code_is_never_dropped_as_a_mark(): void
    {
        $cells = $this->column(5, 1, 11, 'CCFF33');
        $cells[5][1] = 'З';
        [, $strips] = $this->readOut($this->xlsx(['Палатки' => $this->block(2024, 'Май', ['Alfa 3' => 12], $cells)]), ['--colour-strips' => true]);

        $this->assertContains("Палатки\t2024-05\tAlfa 3\t1\tB\t2024-05-05\t2024-05-05\tЗ\tno\tunmapped", $this->stripLines($strips));
    }

    public function test_a_colour_filling_nearly_every_unit_column_is_flagged_as_a_possible_row_marker(): void
    {
        $fill = ['v' => null, 'fill' => 'CCFF33'];
        $rows = $this->block(2024, 'Май', ['Alfa 3' => 5], [5 => [1 => $fill, 2 => $fill, 3 => $fill, 4 => $fill, 5 => $fill], 9 => [1 => ['v' => null, 'fill' => 'FF3300']]]);

        [, $strips, , $console] = $this->readOut($this->xlsx(['Палатки' => $rows]), ['--colour-strips' => true]);

        $this->assertCount(6, $this->stripLines($strips), 'nothing is dropped: the doubt is only named');
        $this->assertStringContainsString('COLOUR LIKELY A ROW MARKER, NOT OCCUPANCY? Палатки / 2024-05 2024-05-05..2024-05-05: 5 of 5 unit columns', $console);
        $this->assertStringNotContainsString('2024-05-09..2024-05-09', $console);
        $this->assertStringContainsString('unknown (colour only): 6', $console);
    }

    public function test_merged_cells_in_day_rows_are_named_and_say_whether_they_hold_a_code(): void
    {
        $rows = $this->block(2024, 'Май', ['Alfa 3' => 2], [3 => [1 => 'З'], 8 => [1 => 'С']]);
        // day 3 is row 7 of the sheet (4 header rows, day 1 = row 5); merge B7:C7
        $file = $this->xlsx(['Палатки' => $rows], ['Палатки' => [[1, 7, 2, 7]]]);

        [, , $unread] = $this->readOut($file);

        $this->assertStringContainsString("Палатки\t2024-05\tmerged-cells-in-day-rows\tB\t3\t3\t1\twidth=2,top-left-is-legend-code\n", $unread);
    }

    public function test_a_block_that_starts_on_the_third_is_read_by_its_own_day_column(): void
    {
        $rows = $this->block(2024, 'Май', ['Alfa 3' => 1], [3 => [1 => 'З'], 5 => [1 => 'С']], 31, 3);

        [, $strips, $unread] = $this->readOut($this->xlsx(['Палатки' => $rows]));

        $this->assertSame(["Палатки\t2024-05\tAlfa 3\t1\tB\t2024-05-03\t2024-05-05\tЗ>С\tyes\tunmapped"], $this->stripLines($strips));
        $this->assertStringContainsString("Палатки\t2024-05\tdays-missing-before-first-row\t\t1\t2\t1\t", $unread);
    }

    public function test_a_day_column_that_does_not_fit_the_month_leaves_the_block_unread(): void
    {
        $rows = $this->block(2024, 'Май', ['Alfa 3' => 1], [3 => [1 => 'З'], 5 => [1 => 'С']]);
        $rows[8][0] = 25; // the sheet's own day column contradicts itself

        [, $strips, $unread, $console] = $this->readOut($this->xlsx(['Палатки' => $rows]));

        $this->assertSame([], $this->stripLines($strips));
        $this->assertStringContainsString("Палатки\t2024-05\tday-column-does-not-match-month\t\t1\t31\t1\t", $unread);
        $this->assertStringContainsString('BLOCK NOT READ: Палатки / 2024-05', $console);
    }

    public function test_template_day_numbers_running_past_the_filled_days_do_not_unread_the_block(): void
    {
        $rows = $this->block(2024, 'Май', ['Alfa 3' => 1], [3 => [1 => 'З'], 5 => [1 => 'С']]);
        for ($i = 4 + 25; $i < 4 + 31; $i++) { // days 26..31: the template's day column starts over, no day cell in the rows
            $rows[$i][0] = 1;
        }

        [, $strips, $unread, $console] = $this->readOut($this->xlsx(['Палатки' => $rows]));

        $this->assertSame(["Палатки\t2024-05\tAlfa 3\t1\tB\t2024-05-03\t2024-05-05\tЗ>С\tyes\tunmapped"], $this->stripLines($strips));
        $this->assertStringContainsString("Палатки\t2024-05\tday-column-off-in-empty-rows\t\t26\t31\t1\trows-without-day-cells=6\n", $unread);
        $this->assertStringNotContainsString('day-column-does-not-match-month', $unread);
        $this->assertStringNotContainsString('BLOCK NOT READ', $console);
    }

    public function test_a_wrong_day_number_on_a_row_that_holds_a_day_cell_still_leaves_the_block_unread(): void
    {
        $rows = $this->block(2024, 'Май', ['Alfa 3' => 1], [3 => [1 => 'З'], 28 => [1 => 'С']]);
        $rows[4 + 27][0] = 1; // the closing row's own day number is wrong

        [, $strips, $unread, $console] = $this->readOut($this->xlsx(['Палатки' => $rows]));

        $this->assertSame([], $this->stripLines($strips));
        $this->assertStringContainsString("day-column-does-not-match-month", $unread);
        $this->assertStringContainsString('BLOCK NOT READ: Палатки / 2024-05', $console);
    }

    public function test_a_block_with_no_day_cell_at_all_is_read_and_empty_whatever_its_day_column_says(): void
    {
        $rows = $this->block(2024, 'Май', ['Alfa 3' => 1]);
        for ($i = 4 + 5; $i < 4 + 31; $i++) {
            $rows[$i][0] = 1;
        }

        [, $strips, $unread, $console] = $this->readOut($this->xlsx(['Палатки' => $rows]));

        $this->assertSame([], $this->stripLines($strips));
        $this->assertStringContainsString("Палатки\t2024-05\tday-column-off-in-empty-rows\t\t6\t31\t1\trows-without-day-cells=26\n", $unread);
        $this->assertStringContainsString('BLOCKS: 1 read, 0 not read', $console);
    }

    public function test_a_block_whose_header_is_not_recognised_gives_a_count_not_strips(): void
    {
        $rows = [['Общее кол-во'], [2023], ['Кол-во', 1, 2], ['Июнь', 1.0, 10]];
        for ($d = 1; $d <= 30; $d++) {
            $rows[] = [$d, $d === 4 ? 'З' : null, $d === 9 ? 'С' : null];
        }

        [, $strips, $unread] = $this->readOut($this->xlsx(['Коврики' => $rows]));

        $this->assertSame([], $this->stripLines($strips));
        $this->assertSame("sheet\tblock\treason\tcolumn\tday_from\tday_to\tcells\tdetail\nКоврики\t2023-06\tblock-header-unrecognised\t\t\t\t1\tlegend-codes-in-day-cells=2\n", $unread);
    }

    public function test_the_item_description_sheet_is_named_and_none_of_its_cells_are_read(): void
    {
        $reader = new SheetBookingStripsReader;
        $file = $this->xlsx([
            'Палатки' => $this->block(2024, 'Май', ['Alfa 3' => 1], [1 => [1 => 'З']]),
            'шлемы' => $this->block(2024, 'Май', ['Black M' => 1], [1 => [1 => 'З']]),
        ]);

        $result = $reader->read($file);

        $this->assertSame(['Палатки'], array_values(array_unique(array_column($reader->accessLog(), 0))));
        $this->assertContains('item-sheet-not-read', array_column($result->unread, 'reason'));
    }

    public function test_rows_are_touched_only_where_the_boundary_says(): void
    {
        $may = $this->block(2024, 'Май', ['Alfa 3' => 1], [3 => [1 => 'З']]);
        $junk = [['Примітка'], [null, self::PHONE, self::PERSON]]; // between blocks: column A is all anyone may look at
        $june = $this->block(2024, 'Июнь', ['Alfa 3' => 1], [], 30);
        $reader = new SheetBookingStripsReader;
        $reader->read($this->xlsx(['Палатки' => array_merge($may, $junk, $june)]));

        $monthRows = [4, 4 + 31 + 2 + 4]; // May: row 4; June: after 31 day rows and the two junk rows
        $dayRows = [];
        foreach ($monthRows as $i => $mr) {
            $dayRows[$mr] = range($mr + 1, $mr + ($i === 0 ? 31 : 30));
        }
        foreach ($reader->accessLog() as [$sheet, $row, $col, $phase]) {
            if ($phase === 'scan') {
                $this->assertSame(0, $col, "scan phase touched column {$col} of row {$row}");
            } elseif ($phase === 'header') {
                $this->assertContains($row, [3, 4, $monthRows[1] - 1, $monthRows[1]], "header phase touched row {$row}");
            } else {
                $inDays = false;
                foreach ($dayRows as $rs) {
                    $inDays = $inDays || in_array($row, $rs, true);
                }
                $this->assertTrue($inDays, "day phase touched row {$row} outside every day window");
            }
        }
        $this->assertNotEmpty(array_filter($reader->accessLog(), fn ($e) => $e[3] === 'day' && $e[2] > 0), 'the day cells were not read at all');
    }

    public function test_a_day_index_column_on_the_right_is_not_data(): void
    {
        $rows = $this->block(2024, 'Май', ['Alfa 3' => 1], [3 => [1 => 'З'], 5 => [1 => 'С']]);
        foreach ($rows as $i => &$r) {
            if ($i >= 4) {
                $r[3] = $r[0]; // the copy of the day numbers the owner keeps at the right edge
            }
        }
        unset($r);

        [, $strips, $unread] = $this->readOut($this->xlsx(['Палатки' => $rows]));

        $this->assertCount(1, $this->stripLines($strips));
        $this->assertSame("sheet\tblock\treason\tcolumn\tday_from\tday_to\tcells\tdetail\n", $unread);
    }

    public function test_a_block_cut_short_by_the_next_header_is_named_and_the_next_block_still_reads(): void
    {
        $may = $this->block(2024, 'Май', ['Alfa 3' => 1], [3 => [1 => 'З']], 30); // no 31st row
        $june = $this->block(2024, 'Июнь', ['Alfa 3' => 1], [2 => [1 => 'С']], 30);

        [, $strips, $unread] = $this->readOut($this->xlsx(['Палатки' => array_merge($may, $june)]));

        $this->assertSame(["Палатки\t2024-05\tAlfa 3\t1\tB\t2024-05-03\t2024-06-02\tЗ>С\tyes\tunmapped"], $this->stripLines($strips));
        $this->assertStringContainsString("Палатки\t2024-05\tblock-shorter-than-month\t\t31\t31\t1\t", $unread);
    }

    public function test_a_month_name_in_the_model_row_and_a_repeated_month_are_named(): void
    {
        $may = $this->block(2024, 'Май', ['Alfa 3' => 1, 'Август' => 1]);
        $again = $this->block(2024, 'Май', ['Alfa 3' => 1]);

        [, , $unread] = $this->readOut($this->xlsx(['Палатки' => array_merge($may, $again)]));

        $this->assertStringContainsString("Палатки\t2024-05\tmonth-name-in-model-row\tC\t\t\t1\t", $unread);
        $this->assertStringContainsString("Палатки\t2024-05#2\tduplicate-month-block\t\t\t\t1\t", $unread);
        $this->assertStringContainsString("Палатки\t2024-05#2\tblock-not-after-previous\t\t\t\t1\t", $unread);
    }

    public function test_rereading_gives_byte_identical_files(): void
    {
        $rows = array_merge(
            $this->block(2024, 'Май', ['Zeta 4' => 2, 'Alfa 3' => 2], [3 => [1 => 'З', 2 => 'УБ', 4 => 'ОБ'], 9 => [1 => 'С', 2 => 'С', 3 => self::PHONE, 4 => ['v' => null, 'fill' => 'FF0000']]]),
            $this->block(2024, 'Июнь', ['Alfa 3' => 2, 'Zeta 4' => 2], [4 => [3 => 'З'], 5 => [3 => 'С']], 30),
        );
        $file = $this->xlsx(['Рюкзаки' => $this->block(2024, 'Май', ['K 1' => 1], [1 => [1 => 'УБ']]), 'Палатки' => $rows]);

        [, $a1, $a2, $a3] = $this->readOut($file, [], 'a');
        [, $b1, $b2, $b3] = $this->readOut($file, [], 'b');

        $this->assertNotSame('', $a1);
        $this->assertSame($a1, $b1);
        $this->assertSame($a2, $b2);
        $this->assertSame(str_replace(['/a.tsv', '/a-unread.tsv'], ['/b.tsv', '/b-unread.tsv'], $a3), $b3);
        $this->assertSame(hash('sha256', $a1), hash('sha256', file_get_contents($this->dir.'/b.tsv')));
        $models = array_map(fn ($l) => explode("\t", $l)[0]."\0".explode("\t", $l)[2], $this->stripLines($a1));
        $sorted = $models;
        usort($sorted, 'strcmp');
        $this->assertSame($sorted, $models, 'strips are ordered by sheet, then model, by code points; not by where they sit in the file');
        $this->assertGreaterThan(1, count(array_unique($models)));
    }

    public function test_missing_and_foreign_files_are_refused_plainly(): void
    {
        [$code, , , $console] = $this->readOut($this->dir.'/nope.xlsx');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('File not found or unreadable', $console);

        file_put_contents($this->dir.'/not.xlsx', 'just text');
        [$code, , , $console] = $this->readOut($this->dir.'/not.xlsx');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('Not an xlsx file', $console);
    }

    public function test_it_only_selects_and_changes_no_row(): void
    {
        $tables = ['rental_bookings', 'orders', 'clients', 'fleet_units', 'catalogue_products', 'occupancies', 'deposits'];
        $count = fn () => array_map(fn ($t) => DB::table($t)->count(), $tables);
        $before = $count();

        $queries = [];
        DB::listen(function ($q) use (&$queries) {
            $queries[] = $q->sql;
        });
        $this->readOut($this->twoMonths());

        $this->assertNotEmpty($queries, 'the comparison with rental_bookings did not query');
        foreach ($queries as $sql) {
            $this->assertMatchesRegularExpression('/^\s*select\b/i', $sql, 'a non-SELECT statement ran: '.preg_replace('/\s+/', ' ', substr($sql, 0, 40)));
        }
        $this->assertSame($before, $count());
    }

    private function product(string $slug): int
    {
        return CatalogueProduct::create(['slug' => $slug, 'servicing_days' => 1, 'tracks_units' => false])->id;
    }

    private function booking(?int $productId, string $from, string $to): void
    {
        static $n = 0;
        $n++;
        $clientId = DB::table('clients')->insertGetId(['name' => 'C'.$n, 'source_site' => 'prokat', 'created_at' => now(), 'updated_at' => now()]);
        $orderId = DB::table('orders')->insertGetId([
            'site' => 'prokat', 'customer_id' => $clientId, 'status' => 'request', 'channel' => 'site', 'currency' => 'UAH',
            'total_amount' => 1, 'discount_amount' => 0, 'shipping_amount' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $loc = DB::table('locations')->insertGetId(['code' => 'l'.$n, 'name' => 'L', 'role' => 'customer', 'address' => 'A', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('rental_bookings')->insert([
            'order_id' => $orderId, 'catalogue_product_id' => $productId, 'quantity' => 1, 'date_from' => $from, 'date_to' => $to,
            'billed_days' => 1, 'is_weekend' => false, 'unit_price' => 1, 'total_price' => 1, 'deposit_amount' => null,
            'status' => 'returned', 'channel' => 'site', 'pickup_location_id' => $loc, 'return_location_id' => $loc,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_the_comparison_gives_three_numbers_and_each_has_its_reason(): void
    {
        $alfa = $this->product('alfa');
        $other = $this->product('other');
        file_put_contents($this->dir.'/map.tsv', "sheet\tmodel\tproduct_id\tcandidate\nПалатки\tAlfa 3\t{$alfa}\t\n");

        // strips: Alfa 3 d3-6 (booked), Alfa 3 d10-14 (not booked), Bravo 2 d20 (model without a product)
        $rows = $this->block(2024, 'Май', ['Alfa 3' => 2, 'Bravo 2' => 1], [
            3 => [1 => 'З'], 6 => [1 => 'С'], 10 => [2 => 'З'], 14 => [2 => 'С'], 20 => [3 => 'З'],
        ]);
        $this->booking($alfa, '2024-05-05', '2024-05-07');   // matches the first strip
        $this->booking($alfa, '2024-05-25', '2024-05-27');   // in the sheet's month, no strip: db-only
        $this->booking($alfa, '2024-08-01', '2024-08-03');   // no block for August: outside the window
        $this->booking($other, '2024-05-05', '2024-05-07');  // a product no sheet model maps to
        $this->booking(null, '2024-05-05', '2024-05-07');    // no product at all

        [, $strips, , $console] = $this->readOut($this->xlsx(['Палатки' => $rows]));

        $this->assertSame([
            "Палатки\t2024-05\tAlfa 3\t1\tB\t2024-05-03\t2024-05-06\tЗ>С\tyes\tmatch",
            "Палатки\t2024-05\tAlfa 3\t2\tC\t2024-05-10\t2024-05-14\tЗ>С\tyes\tsheet-only",
            "Палатки\t2024-05\tBravo 2\t1\tD\t2024-05-20\t2024-05-20\tЗ\tno\tunmapped",
        ], $this->stripLines($strips));
        $this->assertStringContainsString('STRIPS vs DATABASE (5 bookings): match 1, sheet-only 1, unmapped model 1', $console);
        $this->assertStringContainsString('BOOKINGS vs SHEET: matched 1, db-only 1, outside sheet window 1, product not on sheet 2', $console);
    }

    public function test_it_counts_the_strips_after_the_given_day(): void
    {
        $rows = $this->block(2024, 'Май', ['Alfa 3' => 3], [
            3 => [1 => 'З'], 6 => [1 => 'С'],          // before
            12 => [2 => 'З'], 18 => [2 => 'С'],        // spans the 15th
            20 => [3 => 'УБ'],                         // later, not closed
        ]);

        [, , , $console] = $this->readOut($this->xlsx(['Палатки' => $rows]), ['--today' => '2024-05-15']);

        $this->assertStringContainsString('STRIPS AFTER 2024-05-15: 1 start later, 1 span the day (to >= day); 0 of the latter not closed', $console);
        $this->assertStringContainsString('FUTURE STRIPS STARTING 2024-05: 2', $console);
    }

    public function test_the_reconciler_overlaps_by_days_inclusive(): void
    {
        $strip = ['sheet' => 'Палатки', 'model' => 'M', 'from' => '2024-05-10', 'to' => '2024-05-12'];
        $blocks = [['sheet' => 'Палатки', 'ym' => '2024-05', 'read' => true]];
        $r = fn (string $from, string $to) => (new SheetStripsReconciler)->reconcile(
            [$strip], $blocks, ["Палатки\tM" => 7], [['id' => 1, 'product' => 7, 'from' => $from, 'to' => $to]], '2024-01-01'
        )['verdicts'][0];

        $this->assertSame('match', $r('2024-05-12', '2024-05-20'), 'the last day counts');
        $this->assertSame('match', $r('2024-05-01', '2024-05-10'), 'the first day counts');
        $this->assertSame('sheet-only', $r('2024-05-13', '2024-05-20'));
        $this->assertSame('sheet-only', $r('2024-05-01', '2024-05-09'));
    }

    public function test_the_command_is_registered(): void
    {
        $this->assertArrayHasKey('rental:fleet:read-sheet-bookings', Artisan::all());
    }
}
