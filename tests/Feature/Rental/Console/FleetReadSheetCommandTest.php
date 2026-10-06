<?php

namespace Tests\Feature\Rental\Console;

use App\Modules\Rental\Fleet\Sheet\FleetSheetReader;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Tests\TestCase;

/**
 * P-122: `rental:fleet:read-sheet`. Fixtures are generated with the openspout writer into
 * a temporary directory; nothing binary is committed and no database is touched.
 */
class FleetReadSheetCommandTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/p122-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir.'/*') ?: [] as $f) {
            unlink($f);
        }
        rmdir($this->dir);
        parent::tearDown();
    }

    /** @param array<string,list<list<mixed>>> $sheets */
    private function xlsx(array $sheets, string $name = 'sheet.xlsx'): string
    {
        $path = $this->dir.'/'.$name;
        $w = new Writer;
        $w->openToFile($path);
        $first = true;
        foreach ($sheets as $title => $rows) {
            $sheet = $first ? $w->getCurrentSheet() : $w->addNewSheetAndMakeItCurrent();
            $first = false;
            $sheet->setName($title);
            foreach ($rows as $r) {
                $w->addRow(new Row(array_map(fn ($v) => $v instanceof \OpenSpout\Common\Entity\Cell ? $v : \OpenSpout\Common\Entity\Cell::fromValue($v), $r)));
            }
        }
        $w->close();

        return $path;
    }

    /** One block: marker, group, quantity, month+models, day rows. */
    private function block(string $month, string $group, array $models, array $days = []): array
    {
        // $models: name => units; the name sits in the first column of its span.
        $groupRow = ['', $group];
        $qty = ['Кол-во'];
        $names = [$month];
        foreach ($models as $name => $units) {
            for ($i = 1; $i <= $units; $i++) {
                $names[] = $i === 1 ? $name : null;
                $qty[] = $i;
                if (count($groupRow) < count($qty)) {
                    $groupRow[] = null;
                }
            }
        }

        return array_merge([['Общее кол-во'], $groupRow, $qty, $names], $days);
    }

    private function readOut(string $file, ?string $out = null): array
    {
        $out ??= $this->dir.'/out.tsv';
        $code = $this->artisan('rental:fleet:read-sheet', ['file' => $file, '--output' => $out])->run();

        return [$code, is_file($out) ? file_get_contents($out) : null];
    }

    public function test_it_reads_the_file_and_writes_the_tsv(): void
    {
        $file = $this->xlsx(['Палатки' => $this->block('Май', '2-х местные', ['Alfa 3' => 3, 'Bravo 3 ALU' => 2])]);

        $this->artisan('rental:fleet:read-sheet', ['file' => $file, '--output' => $this->dir.'/out.tsv'])
            ->expectsOutputToContain('Палатки: 2 models, 5 units, 1 blocks read, 0 unread')
            ->assertSuccessful();

        $this->assertSame(
            "sheet\tgroup\tmodel\tunits\tblocks\tfirst_block\tlast_block\n".
            "Палатки\t2-х местные\tAlfa 3\t3\t1\t#1 Май\t#1 Май\n".
            "Палатки\t2-х местные\tBravo 3 ALU\t2\t1\t#1 Май\t#1 Май\n",
            file_get_contents($this->dir.'/out.tsv')
        );
    }

    public function test_rereading_gives_byte_identical_output(): void
    {
        $rows = array_merge(
            $this->block('Май', 'g', ['Zeta 4' => 2, 'Alfa 3' => 3, 'Äpple' => 1]),
            $this->block('Июнь', 'g', ['Alfa 3' => 1, 'Zeta 4' => 2]),
        );
        $file = $this->xlsx(['Палатки' => $rows, 'Рюкзаки' => $this->block('Май', 'x', ['K 1' => 1])]);

        [, $a] = $this->readOut($file, $this->dir.'/a.tsv');
        [, $b] = $this->readOut($file, $this->dir.'/b.tsv');

        $this->assertNotNull($a);
        $this->assertSame($a, $b);
        $this->assertStringEndsWith("\n", $a);
        $this->assertStringNotContainsString("\r", $a);
        $lines = explode("\n", trim($a));
        $keys = array_map(fn ($l) => implode("\t", array_slice(explode("\t", $l), 0, 3)), array_slice($lines, 1));
        $sorted = $keys;
        usort($sorted, 'strcmp');
        $this->assertSame($sorted, $keys, 'rows are sorted by code points');
    }

    public function test_unrecognised_sheets_and_blocks_are_named_not_skipped_silently(): void
    {
        $shifted = [['Общее кол-во'], ['', 'g'], [1.0, 10, 100], ['Кол-во', 1, 2]]; // no month row anywhere
        $file = $this->xlsx([
            'Палатки' => $this->block('Май', 'g', ['Alfa 3' => 1]),
            'Коврики' => $shifted,
            'Остальное' => [['что-то'], ['другое']],
            'Ремонт' => [['дата', 'що']],
        ]);

        $this->artisan('rental:fleet:read-sheet', ['file' => $file, '--output' => $this->dir.'/o.tsv'])
            ->expectsOutputToContain('UNREAD SHEET: Коврики')
            ->expectsOutputToContain("UNREAD BLOCK: Коврики / row 4: 'Кол-во' row is not followed by a month row")
            ->expectsOutputToContain('UNREAD SHEET: Остальное')
            ->expectsOutputToContain("UNREAD BLOCK: Остальное: no 'Общее кол-во' marker and no 'Кол-во' row found")
            ->expectsOutputToContain('Коврики: 0 models, 0 units, 0 blocks read, 1 unread')
            ->expectsOutputToContain('NOT A CALENDAR (skipped): Ремонт')
            ->assertSuccessful();
        $this->assertStringNotContainsString('Коврики', file_get_contents($this->dir.'/o.tsv'));
    }

    public function test_numbers_in_the_model_row_make_the_block_unread_not_models(): void
    {
        $rows = [['Общее кол-во'], ['', 'g'], ['Кол-во', 1, 2, 3], ['Май', 1.0, 10, 100]];
        $file = $this->xlsx(['Коврики' => $rows]);

        $this->artisan('rental:fleet:read-sheet', ['file' => $file, '--output' => $this->dir.'/o.tsv'])
            ->expectsOutputToContain('model row holds numbers instead of names')
            ->expectsOutputToContain('UNREAD SHEET: Коврики')
            ->assertSuccessful();
        $this->assertSame("sheet\tgroup\tmodel\tunits\tblocks\tfirst_block\tlast_block\n", file_get_contents($this->dir.'/o.tsv'));
    }

    public function test_a_month_inside_the_model_row_is_dropped_and_named(): void
    {
        $rows = $this->block('Май', 'g', ['Alfa 3' => 2, 'Август' => 1, 'Omega 2' => 1]);
        $file = $this->xlsx(['Палатки' => $rows]);

        $this->artisan('rental:fleet:read-sheet', ['file' => $file, '--output' => $this->dir.'/o.tsv'])
            ->expectsOutputToContain('DROPPED MONTH IN MODEL ROW: Палатки / #1 Май: Август')
            ->assertSuccessful();
        $tsv = file_get_contents($this->dir.'/o.tsv');
        $this->assertStringNotContainsString('Август', $tsv);
        $this->assertStringContainsString("Alfa 3\t2", $tsv);
        $this->assertStringContainsString("Omega 2\t1", $tsv);
    }

    public function test_nothing_below_the_month_row_is_read(): void
    {
        $days = [
            ['1', '+380501112233', 'ПЕРСОНАЛЬНІ ДАНІ', 'Кол-во'],
            ['2', 'ПЕРСОНАЛЬНІ ДАНІ', '+380670000000'],
            ['3', 'Май', 'ПЕРСОНАЛЬНІ ДАНІ'],
        ];
        // Block 1: header rows 1-4, days 5-7. Block 2: header rows 8-11, days 12-14.
        $rows = array_merge(
            $this->block('Май', 'g', ['Alfa 3' => 2], $days),
            $this->block('Июнь', 'g', ['Alfa 3' => 2], $days),
        );
        $file = $this->xlsx(['Палатки' => $rows]);

        [, $tsv] = $this->readOut($file);
        $this->assertStringNotContainsString('ПЕРСОНАЛЬНІ', $tsv);
        $this->assertStringNotContainsString('+380', $tsv);
        $this->assertStringContainsString("Alfa 3\t2\t2\t#1 Май\t#2 Июнь", $tsv);

        // The boundary itself: day rows are only ever touched in column 0, in the scan phase.
        $reader = new FleetSheetReader;
        $reader->read($file);
        $dayRows = [5, 6, 7, 12, 13, 14];
        $touched = array_filter($reader->accessLog(), fn ($a) => in_array($a[1], $dayRows, true));
        $this->assertNotEmpty($touched, 'the scan does look at column A of day rows');
        foreach ($touched as [, $row, $col, $phase]) {
            $this->assertSame(0, $col, "day row {$row}: column {$col} was read");
            $this->assertSame('scan', $phase);
        }
        // Header rows are read in full, and only header rows.
        $header = array_filter($reader->accessLog(), fn ($a) => $a[3] === 'header' && $a[2] > 0);
        foreach ($header as [, $row]) {
            $this->assertContains($row, [2, 3, 4, 9, 10, 11]);
        }
    }

    public function test_missing_file_and_wrong_format_are_refused_clearly(): void
    {
        $this->artisan('rental:fleet:read-sheet', ['file' => $this->dir.'/nope.xlsx', '--output' => $this->dir.'/o.tsv'])
            ->expectsOutputToContain('File not found')
            ->assertFailed();

        file_put_contents($this->dir.'/fake.xlsx', "a,b\n1,2\n");
        $this->artisan('rental:fleet:read-sheet', ['file' => $this->dir.'/fake.xlsx', '--output' => $this->dir.'/o.tsv'])
            ->expectsOutputToContain('Not an xlsx file')
            ->assertFailed();

        $this->assertFileDoesNotExist($this->dir.'/o.tsv');
    }

    public function test_units_are_the_maximum_over_blocks_not_the_last_block(): void
    {
        $rows = array_merge(
            $this->block('Май', 'g', ['Alfa 3' => 18]),
            $this->block('Июнь', 'g', ['Alfa 3' => 5]),
            $this->block('Июль', 'g', ['Alfa 3' => 2]),
        );
        $file = $this->xlsx(['Палатки' => $rows]);

        [, $tsv] = $this->readOut($file);
        $this->assertSame("Палатки\tg\tAlfa 3\t18\t3\t#1 Май\t#3 Июль", explode("\n", $tsv)[1]);
    }

    public function test_a_block_without_the_general_marker_is_read_and_carries_its_year(): void
    {
        $withMarker = $this->block('Май', 'g', ['Alfa 3' => 3]);
        $withMarker[1][0] = 2023; // year in column A of the group row
        $noMarker = array_slice($this->block('Липень', 'g', ['Alfa 3' => 1, 'Alfa 2' => 1]), 1);
        $noMarker[0][0] = 2026;
        $file = $this->xlsx(['Палатки' => array_merge($withMarker, $noMarker)]);

        $this->artisan('rental:fleet:read-sheet', ['file' => $file, '--output' => $this->dir.'/o.tsv'])
            ->expectsOutputToContain('Палатки: 2 models, 4 units, 2 blocks read, 0 unread')
            ->assertSuccessful();
        $tsv = file_get_contents($this->dir.'/o.tsv');
        $this->assertStringContainsString("Alfa 3\t3\t2\t#1 Май 2023\t#2 Липень 2026", $tsv);
        $this->assertStringContainsString("Alfa 2\t1\t1\t#2 Липень 2026\t#2 Липень 2026", $tsv);
    }

    public function test_a_marker_with_no_quantity_row_is_named_not_lost(): void
    {
        $rows = array_merge($this->block('Май', 'g', ['Alfa 3' => 1]), [['Общее кол-во'], ['x'], ['y'], ['z'], ['w'], ['v']]);
        $file = $this->xlsx(['Палатки' => $rows]);

        $this->artisan('rental:fleet:read-sheet', ['file' => $file, '--output' => $this->dir.'/o.tsv'])
            ->expectsOutputToContain('Палатки: 1 models, 1 units, 1 blocks read, 1 unread')
            ->expectsOutputToContain("UNREAD BLOCK: Палатки / row 5: marker 'Общее кол-во' without a 'Кол-во' row below it")
            ->assertSuccessful();
    }

    public function test_a_model_with_no_number_at_all_is_named_and_kept_out_of_the_list(): void
    {
        $rows = [['Общее кол-во'], ['', 'g'], ['Кол-во', 1, null, 1], ['Май', 'Bell 3', 'Bell 4', 'Alfa 2']];
        // Bell 3 sits over an empty Кол-во cell, Bell 4 over an empty one too; only Alfa 2 has a number.
        $rows[2] = ['Кол-во', null, 1, 2];
        $file = $this->xlsx(['Палатки' => $rows]);

        $this->artisan('rental:fleet:read-sheet', ['file' => $file, '--output' => $this->dir.'/o.tsv'])
            ->expectsOutputToContain('MODEL WITHOUT NUMBERS (kept out of the list): Палатки / Bell 3 (1 blocks)')
            ->assertSuccessful();
        $tsv = file_get_contents($this->dir.'/o.tsv');
        $this->assertStringNotContainsString('Bell 3', $tsv);
        $this->assertStringContainsString("Bell 4\t1", $tsv);
    }

    public function test_formula_text_never_counts_as_a_unit(): void
    {
        $rows = $this->block('Май', 'g', ['Alfa 3' => 2]);
        $rows[2][] = new \OpenSpout\Common\Entity\Cell\FormulaCell('=1+A5', null, null); // empty computed value
        $rows[2][] = '=';                                                                      // formula text as a string
        $rows[3][] = null;
        $file = $this->xlsx(['Палатки' => $rows]);

        [, $tsv] = $this->readOut($file);
        $this->assertStringContainsString("Alfa 3\t2\t1", $tsv);
    }

    public function test_the_command_is_registered(): void
    {
        $this->assertArrayHasKey('rental:fleet:read-sheet', \Illuminate\Support\Facades\Artisan::all());
    }
}
