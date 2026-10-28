<?php

namespace Tests\Feature\Rental\Console;

use App\Modules\Rental\Fleet\Sheet\FleetSheetReader;
use App\Modules\Rental\Fleet\Sheet\FleetSheetResult;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\FormulaCell;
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
                $w->addRow(new Row(array_map(fn ($v) => $v instanceof Cell ? $v : Cell::fromValue($v), $r)));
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

    /** P-125: Bell 3 on a sheet with a "Кол-во" row, no numbered column of its own. */
    private function bellSheets(): array
    {
        return [
            'Палатки' => [['Общее кол-во'], ['', 'g'], ['Кол-во', null, 1, 2], ['Май', 'Bell 3', 'Alfa 2']],
            'Рюкзаки' => $this->unnumbered(['Scout 65']),
        ];
    }

    public function test_a_named_model_with_no_number_on_a_sheet_with_a_quantity_row_has_zero(): void
    {
        $result = (new FleetSheetReader)->read($this->xlsx($this->bellSheets()));
        $units = array_column($result->rows, 'units', 'model');

        $this->assertSame(0, $units['Bell 3']);
        $this->assertSame(2, $units['Alfa 2']);
        $this->assertSame(2, $result->sheets['Палатки']['units']);
        $this->assertSame(2, $result->sheets['Палатки']['models']);
    }

    public function test_a_model_on_a_sheet_without_a_quantity_row_is_empty_and_never_zero(): void
    {
        $result = (new FleetSheetReader)->read($this->xlsx($this->bellSheets()));
        $scout = array_values(array_filter($result->rows, fn ($r) => $r['model'] === 'Scout 65'))[0];

        $this->assertNull($scout['units']);
        $this->assertNotSame(0, $scout['units']);
    }

    public function test_zero_and_empty_differ_in_the_bytes_of_the_file(): void
    {
        [, $tsv] = $this->readOut($this->xlsx($this->bellSheets()));
        $lines = explode("\n", $tsv);

        $this->assertContains("Палатки\tg\tBell 3\t0\t1\t#1 Май\t#1 Май", $lines);
        $this->assertContains("Рюкзаки\t\tScout 65\t\t1\t#1 Май 2023\t#1 Май 2023", $lines);
        $bell = array_values(array_filter($lines, fn ($l) => str_contains($l, 'Bell 3')))[0];
        $scout = array_values(array_filter($lines, fn ($l) => str_contains($l, 'Scout 65')))[0];
        $this->assertSame('30', bin2hex(explode("\t", $bell)[3]), 'zero is the single byte 0x30');
        $this->assertSame('', explode("\t", $scout)[3], 'empty is no byte at all');
    }

    public function test_there_is_no_separate_line_for_a_model_without_numbers(): void
    {
        $file = $this->xlsx($this->bellSheets());

        $this->artisan('rental:fleet:read-sheet', ['file' => $file, '--output' => $this->dir.'/o.tsv'])
            ->doesntExpectOutputToContain('MODEL WITHOUT NUMBERS')
            ->expectsOutputToContain('of them zero: 1')
            ->assertSuccessful();
    }

    public function test_the_helmets_sheet_is_named_as_item_descriptions_and_gives_no_rows(): void
    {
        $file = $this->xlsx([
            'Палатки' => $this->block('Май', 'g', ['Alfa 3' => 2]),
            'шлемы' => $this->unnumbered(['черный М', 'серый 55-56', 'BOLLE 56-58']),
        ]);
        $reader = new FleetSheetReader;
        $result = $reader->read($file);

        $this->assertCount(1, $result->itemSheets);
        $this->assertStringStartsWith('шлемы: ', $result->itemSheets[0]);
        $this->assertSame([], $result->unreadSheets);
        $this->assertArrayNotHasKey('шлемы', $result->sheets);
        $this->assertStringNotContainsString('BOLLE', $result->toTsv());
        $this->assertStringNotContainsString('шлемы', $result->toTsv());
        $this->assertSame([], array_filter($reader->accessLog(), fn ($a) => $a[0] === 'шлемы'), 'the sheet is not read at all');

        $this->artisan('rental:fleet:read-sheet', ['file' => $file, '--output' => $this->dir.'/o.tsv'])
            ->expectsOutputToContain('SHEET OF ITEM DESCRIPTIONS, NOT MODELS (not read, no rows): шлемы: ')
            ->assertSuccessful();
    }

    public function test_names_are_not_filtered_by_content_on_backpacks_and_sleeping_bags(): void
    {
        $file = $this->xlsx([
            'Рюкзаки' => $this->unnumbered(['Walrus', 'Камуфляж', 'велобагажник', 'Баул', 'Aether 85']),
            'Спальники' => $this->unnumbered(['Alaska 450', 'Камуфляж']),
        ]);
        $models = array_map(fn ($r) => $r['sheet'].'/'.$r['model'], (new FleetSheetReader)->read($file)->rows);

        foreach (['Рюкзаки/Walrus', 'Рюкзаки/Камуфляж', 'Рюкзаки/велобагажник', 'Рюкзаки/Баул', 'Рюкзаки/Aether 85', 'Спальники/Alaska 450', 'Спальники/Камуфляж'] as $m) {
            $this->assertContains($m, $models);
        }
    }

    public function test_formula_text_never_counts_as_a_unit(): void
    {
        $rows = $this->block('Май', 'g', ['Alfa 3' => 2]);
        $rows[2][] = new FormulaCell('=1+A5', null, null); // empty computed value
        $rows[2][] = '=';                                                                      // formula text as a string
        $rows[3][] = null;
        $file = $this->xlsx(['Палатки' => $rows]);

        [, $tsv] = $this->readOut($file);
        $this->assertStringContainsString("Alfa 3\t2\t1", $tsv);
    }

    /** P-124: a calendar sheet with no "Кол-во" row: year row, filler, month row of names, then days. */
    private function unnumbered(array $names, array $days = [], int $year = 2023, string $month = 'Май'): array
    {
        return array_merge([[$year, 'Мягкие'], [null, 1, 2], [$month, ...$names]], $days);
    }

    public function test_sheets_without_a_quantity_row_give_names_with_an_empty_quantity_not_zero(): void
    {
        $file = $this->xlsx([
            'Палатки' => $this->block('Май', 'g', ['Alfa 3' => 2]),
            'Рюкзаки' => $this->unnumbered(['Scout 65', null, ' Aether  85 ', 'Scout 65']),
        ]);

        $this->artisan('rental:fleet:read-sheet', ['file' => $file, '--output' => $this->dir.'/o.tsv'])
            ->expectsOutputToContain('Рюкзаки: 2 models, units unknown, 1 blocks read, 0 unread')
            ->expectsOutputToContain('Палатки: 1 models, 2 units, 1 blocks read, 0 unread')
            ->doesntExpectOutputToContain('UNREAD SHEET')
            ->assertSuccessful();

        $lines = explode("\n", trim(file_get_contents($this->dir.'/o.tsv')));
        $this->assertContains("Рюкзаки\t\tAether 85\t\t1\t#1 Май 2023\t#1 Май 2023", $lines);
        $this->assertContains("Рюкзаки\t\tScout 65\t\t1\t#1 Май 2023\t#1 Май 2023", $lines, 'a repeated name is one model');
        $this->assertContains("Палатки\tg\tAlfa 3\t2\t1\t#1 Май\t#1 Май", $lines);
    }

    public function test_an_empty_quantity_is_distinguishable_from_zero(): void
    {
        $file = $this->xlsx(['Рюкзаки' => $this->unnumbered(['Scout 65'])]);
        $result = (new FleetSheetReader)->read($file);

        $this->assertNull($result->rows[0]['units']);
        $this->assertNotSame(0, $result->rows[0]['units']);
        $this->assertNull($result->sheets['Рюкзаки']['units']);
        $tsv = $result->toTsv();
        $this->assertStringContainsString("Scout 65\t\t1", $tsv);
        $this->assertStringNotContainsString("Scout 65\t0", $tsv);

        $zero = new FleetSheetResult(
            [['sheet' => 's', 'group' => '', 'model' => 'm', 'units' => 0, 'blocks' => 1, 'first' => 'a', 'last' => 'a']], [], [], [], [], [], [],
        );
        $this->assertStringContainsString("s\t\tm\t0\t1", $zero->toTsv(), 'a real zero is written as 0');
        $this->assertNotSame($tsv, str_replace("\t\t1\t", "\t0\t1\t", $tsv));
    }

    public function test_a_sheet_without_a_quantity_row_whose_model_row_holds_numbers_stays_unread(): void
    {
        $file = $this->xlsx([
            'Коврики' => $this->unnumbered([1, '=2', 3.5], [], 2023, 'Июнь'),
            'Рюкзаки' => $this->unnumbered(['Scout 65']),
        ]);

        $this->artisan('rental:fleet:read-sheet', ['file' => $file, '--output' => $this->dir.'/o.tsv'])
            ->expectsOutputToContain('UNREAD SHEET: Коврики')
            ->expectsOutputToContain('UNREAD BLOCK: Коврики / row 3: model row holds numbers instead of names')
            ->expectsOutputToContain('Коврики: 0 models, 0 units, 0 blocks read, 1 unread')
            ->assertSuccessful();
        $this->assertStringNotContainsString('Коврики', file_get_contents($this->dir.'/o.tsv'));
    }

    public function test_the_boundary_holds_for_sheets_without_a_quantity_row(): void
    {
        $days = [['1', '+380501112233', 'ПЕРСОНАЛЬНІ ДАНІ'], ['2', 'Май', 'ПЕРСОНАЛЬНІ ДАНІ']];
        $file = $this->xlsx(['Рюкзаки' => array_merge($this->unnumbered(['Scout 65'], $days), $this->unnumbered(['Scout 65'], $days, 2024, 'Июнь'))]);

        $reader = new FleetSheetReader;
        $tsv = $reader->read($file)->toTsv();
        $this->assertStringNotContainsString('ПЕРСОНАЛЬНІ', $tsv);
        $this->assertStringNotContainsString('+380', $tsv);
        foreach ($reader->accessLog() as [, $row, $col, $phase]) {
            if (! in_array($row, [3, 8], true)) { // the two month rows
                $this->assertSame(0, $col, "row {$row}: column {$col} was read");
                $this->assertSame('scan', $phase);
            }
        }
    }

    public function test_a_sheet_that_is_not_a_known_calendar_is_not_read_for_month_names(): void
    {
        $file = $this->xlsx(['Ремонт' => [['Май', 'Секрет Клієнта', '+380501112233']]]);
        $reader = new FleetSheetReader;
        $result = $reader->read($file);

        $this->assertSame(['Ремонт'], $result->notCalendar);
        $this->assertSame([], $result->rows);
        $this->assertSame([['Ремонт', 1, 0, 'scan']], $reader->accessLog());
    }

    public function test_a_numbered_column_without_a_name_is_reported_with_coordinates_and_given_to_nobody(): void
    {
        // Alfa 3 = B..D (1,2,3); then a column E with 1 and no name; F continues it (2); G starts Omega 2.
        $rows = [['Общее кол-во'], ['', 'g'], ['Кол-во', 1, 2, 3, 1, 2, 1, 2], ['Июнь', 'Alfa 3', null, null, null, null, 'Omega 2']];
        $file = $this->xlsx(['Палатки' => $rows]);
        $reader = new FleetSheetReader;
        $result = $reader->read($file);

        $byModel = array_column($result->rows, 'units', 'model');
        $this->assertSame(['Alfa 3' => 3, 'Omega 2' => 2], $byModel, 'the nameless column is not added to Alfa 3');
        $this->assertSame(['Палатки / #1 Июнь / column E-F (number 1-2, 2 numbered columns)'], $result->anonymous);

        $this->artisan('rental:fleet:read-sheet', ['file' => $file, '--output' => $this->dir.'/o.tsv'])
            ->expectsOutputToContain('ANONYMOUS NUMBERED COLUMNS (no name above, given to nobody): Палатки / #1 Июнь / column E-F')
            ->expectsOutputToContain('Палатки: 2 models, 5 units, 1 blocks read, 0 unread')
            ->assertSuccessful();
    }

    public function test_a_nameless_column_at_the_start_of_a_row_and_a_single_one_are_reported_too(): void
    {
        $rows = [['Общее кол-во'], ['', 'g'], ['Кол-во', 1, 2, 1, 2, 1], ['Июнь', null, null, 'Alfa 3', null, null]];
        $result = (new FleetSheetReader)->read($this->xlsx(['Палатки' => $rows]));

        $this->assertSame(['Alfa 3' => 2], array_column($result->rows, 'units', 'model'));
        $this->assertSame([
            'Палатки / #1 Июнь / column B-C (number 1-2, 2 numbered columns)',
            'Палатки / #1 Июнь / column F (number 1, 1 numbered columns)',
        ], $result->anonymous);
    }

    public function test_growing_numbers_and_a_name_shifted_left_of_its_number_are_not_anonymous(): void
    {
        // "Hunter 2" has no number under its own column; its 1 sits one column to the right.
        $rows = [['Общее кол-во'], ['', 'g'], ['Кол-во', 1, 2, null, 1, 3], ['Июнь', 'Alfa 3', null, 'Hunter 2']];
        $result = (new FleetSheetReader)->read($this->xlsx(['Палатки' => $rows]));

        $this->assertSame([], $result->anonymous);
        $this->assertSame(['Alfa 3' => 2, 'Hunter 2' => 2], array_column($result->rows, 'units', 'model'));
    }

    public function test_reading_twice_gives_the_same_list_including_names_without_quantity_and_anonymous_columns(): void
    {
        $rows = [['Общее кол-во'], ['', 'g'], ['Кол-во', 1, 2, 1], ['Июнь', 'Alfa 3']];
        $file = $this->xlsx(['Палатки' => $rows, 'Рюкзаки' => $this->unnumbered(['B 1', 'A 2', 'B 1'])]);

        [, $a] = $this->readOut($file, $this->dir.'/a.tsv');
        [, $b] = $this->readOut($file, $this->dir.'/b.tsv');
        $this->assertSame($a, $b);
        $this->assertSame(hash('sha256', $a), hash('sha256', file_get_contents($this->dir.'/b.tsv')));
        $this->assertSame((new FleetSheetReader)->read($file)->anonymous, (new FleetSheetReader)->read($file)->anonymous);
    }

    public function test_reading_runs_no_database_queries(): void
    {
        $queries = [];
        DB::listen(function ($q) use (&$queries) {
            $queries[] = $q->sql;
        });
        $file = $this->xlsx(['Палатки' => $this->block('Май', 'g', ['Alfa 3' => 2]), 'Рюкзаки' => $this->unnumbered(['Scout 65'])]);

        $this->artisan('rental:fleet:read-sheet', ['file' => $file, '--output' => $this->dir.'/o.tsv'])->assertSuccessful();

        $this->assertSame([], $queries, 'the command touched the database');
    }

    public function test_the_command_is_registered(): void
    {
        $this->assertArrayHasKey('rental:fleet:read-sheet', Artisan::all());
    }
}
