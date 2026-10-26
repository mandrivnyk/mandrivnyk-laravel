<?php

namespace Tests\Feature\Docs;

use App\Support\Docs\TaskBoardWriter;
use App\Support\Docs\TaskChecker;
use App\Support\Docs\TaskTemplate;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * docs/tasks/M-01-tasks-check-command.md. Every blocking rule (1-9) has a
 * test that copies the known-good fixture set, introduces exactly ONE
 * breakage and expects exit code 1 plus a message with `file:line`. Every
 * warning (10-14) has a test proving it leaves the exit code at 0.
 *
 * Nothing here touches docs/tasks: fixtures live in tests/Fixtures/Docs and
 * are copied to a temp directory before being broken.
 */
class DocsTasksCheckTest extends TestCase
{
    private const FIXTURES = __DIR__.'/../../Fixtures/Docs';

    private const FIXTURE_CARDS = ['A-01', 'A-02', 'A-03', 'A-04'];

    private const FIXTURE_DONE = ['A-01', 'A-02'];

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = sys_get_temp_dir().'/docs-tasks-check-'.bin2hex(random_bytes(6));
        mkdir($this->dir);
        foreach (glob(self::FIXTURES.'/valid/*.md') as $file) {
            copy($file, $this->dir.'/'.basename($file));
        }
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir.'/*') as $file) {
            unlink($file);
        }
        rmdir($this->dir);

        parent::tearDown();
    }

    /** Replaces one exact string in one fixture file; fails if it is not there, so a test cannot silently break nothing. */
    private function mutate(string $file, string $search, string $replace): void
    {
        $path = $this->dir.'/'.$file;
        $text = file_get_contents($path);
        $this->assertStringContainsString($search, $text, "fixture {$file} lacks [{$search}]");
        file_put_contents($path, str_replace($search, $replace, $text));
    }

    /** Moves A-04 to review on the card, the board and OVERVIEW.md, so that only rule 21 can have a say. */
    private function makeFourthReview(bool $withOwnerCheck, string $section = "## Перевірка власником\n\nДе: `/admin/x`. Що: чи видно кнопку?\n"): void
    {
        $this->mutate('A-04-fourth.md', 'Статус:       todo', 'Статус:       review');
        $this->mutate('README.md', '[Fourth card](A-04-fourth.md) | porter | todo', '[Fourth card](A-04-fourth.md) | porter | review');
        $this->mutate('OVERVIEW.md', '### A-04 — Fourth card · todo', '### A-04 — Fourth card · review');
        if ($withOwnerCheck) {
            file_put_contents($this->dir.'/A-04-fourth.md', "\n".$section, FILE_APPEND);
        }
    }

    /** @return array{0: int, 1: string} */
    private function run_(array $options = []): array
    {
        $code = Artisan::call('docs:tasks:check', ['--path' => $this->dir] + $options);

        return [$code, Artisan::output()];
    }

    private function assertBlocked(string $needle, string $summary = 'блокувальних розбіжностей 1'): string
    {
        [$code, $out] = $this->run_();
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString($needle, $out);
        $this->assertStringContainsString($summary, $out);

        return $out;
    }

    private function assertNotBlocked(string $needle): string
    {
        [$code, $out] = $this->run_();
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('блокувальних розбіжностей 0', $out);
        $this->assertStringContainsString($needle, $out);

        return $out;
    }

    public function test_a_correct_set_is_green(): void
    {
        $dates = $this->datesFile([['A-01', 0]]);
        [$code, $out] = $this->run_(['--dates' => $dates]);
        unlink($dates);

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('прочитано 4 карток; блокувальних розбіжностей 0; попереджень 0', $out);
        // Paren note on the status, prose in Залежності, a paragraph above the
        // block, continuation lines and "агент, модель" all pass as written.
    }

    public function test_rule_1_a_duplicate_status_line_fails_with_both_line_numbers(): void
    {
        $this->mutate('A-01-base.md', "Статус:       done\n", "Статус:       done\nСтатус:       todo\n");

        $out = $this->assertBlocked('A-01-base.md:12 — duplicate [Статус:] lines');
        $this->assertStringContainsString('A-01-base.md:12 and', $out);
        $this->assertStringContainsString('A-01-base.md:13', $out);
    }

    public function test_rule_2_a_status_outside_the_list_fails_with_the_value_printed(): void
    {
        $this->mutate('A-04-fourth.md', 'Статус:       todo', 'Статус:       doing');
        $this->mutate('README.md', '| A-04 | [Fourth card](A-04-fourth.md) | porter | todo |', '| A-04 | [Fourth card](A-04-fourth.md) | porter | doing |');

        $this->assertBlocked('A-04-fourth.md:12 — status [doing] is not one of');
    }

    public function test_rule_3_a_card_without_a_board_row_fails(): void
    {
        $this->mutate('README.md', "| A-04 | [Fourth card](A-04-fourth.md) | porter | todo |\n", '');

        $this->assertBlocked('A-04-fourth.md:3 — card A-04 has no row on the board');
    }

    public function test_rule_3_a_board_row_without_a_file_fails(): void
    {
        $this->mutate('README.md', '| A-04 |', "| B-99 | [Ghost](B-99-ghost.md) | porter | todo |\n| A-04 |");

        $this->assertBlocked('README.md:8 — board row B-99 links to [B-99-ghost.md], which does not exist');
    }

    public function test_rule_4_a_board_status_that_differs_from_the_card_fails(): void
    {
        $this->mutate('README.md', '| A-01 | [Base card](A-01-base.md) | porter | done |', '| A-01 | [Base card](A-01-base.md) | porter | todo |');

        $this->assertBlocked('README.md:5 — A-01: board status [todo] != card status [done] (');
    }

    public function test_rule_4_a_board_executor_that_differs_from_the_card_fails(): void
    {
        $this->mutate('README.md', '| A-02 | [Second card](A-02-second.md) | etl-builder |', '| A-02 | [Second card](A-02-second.md) | porter |');

        $this->assertBlocked('README.md:6 — A-02: board executor [porter] != card executor [etl-builder]');
    }

    public function test_rule_4_the_board_showing_the_model_is_also_a_mismatch(): void
    {
        $this->mutate('README.md', '| A-01 | [Base card](A-01-base.md) | porter |', '| A-01 | [Base card](A-01-base.md) | porter, sonnet |');

        $this->assertBlocked('board executor [porter, sonnet] != card executor [porter]');
    }

    public function test_rule_5_a_field_id_that_differs_from_the_file_name_fails(): void
    {
        $this->mutate('A-03-third.md', 'ID:           A-03', 'ID:           A-33');

        $this->assertBlocked('A-03-third.md:4 — field ID [A-33] != file name ID [A-03]');
    }

    public function test_rule_5_a_heading_id_that_differs_from_the_file_name_fails(): void
    {
        $this->mutate('A-03-third.md', '# A-03: third card', '# A-33: third card');

        $this->assertBlocked('A-03-third.md:1 — heading ID [A-33] != file name ID [A-03]');
    }

    public function test_rule_6_a_missing_required_field_fails(): void
    {
        $this->mutate('A-04-fourth.md', "Мета:         Still to do.\n", '');

        $this->assertBlocked('A-04-fourth.md:3 — required field [Мета] is missing');
    }

    public function test_rule_6_an_empty_required_field_fails(): void
    {
        $this->mutate('A-04-fourth.md', 'Мета:         Still to do.', 'Мета:');

        $this->assertBlocked('A-04-fourth.md:7 — required field [Мета] is empty');
    }

    public function test_rule_7_a_kind_outside_the_list_fails(): void
    {
        $this->mutate('A-04-fourth.md', 'Вид:          функція', 'Вид:          фіча');

        $this->assertBlocked('A-04-fourth.md:8 — [Вид] value [фіча] is not one of');
    }

    public function test_rule_7_a_milestone_outside_the_list_fails(): void
    {
        $this->mutate('A-04-fourth.md', 'Віха:         магазин', 'Віха:         запуск');

        $this->assertBlocked('A-04-fourth.md:9 — [Віха] value [запуск] is not one of');
    }

    public function test_rule_7_a_missing_kind_is_reported_once_by_rule_6(): void
    {
        $this->mutate('A-04-fourth.md', "Вид:          функція\n", '');

        $this->assertBlocked('A-04-fourth.md:3 — required field [Вид] is missing');
    }

    public function test_rule_7_undefined_belongs_to_the_lists_and_only_warns(): void
    {
        $this->mutate('A-04-fourth.md', 'Вид:          функція', 'Вид:          невизначено');
        $this->mutate('A-04-fourth.md', 'Віха:         магазин', 'Віха:         невизначено');

        $this->assertNotBlocked('Віха: невизначено (попередження): 1');
    }

    public function test_rule_7_a_dash_is_not_a_kind_value(): void
    {
        $this->mutate('A-04-fourth.md', 'Вид:          функція', 'Вид:          —');

        $this->assertBlocked('A-04-fourth.md:8 — [Вид] value [—] is not one of');
    }

    public function test_rule_7_a_dash_is_not_a_milestone_value(): void
    {
        $this->mutate('A-04-fourth.md', 'Віха:         магазин', 'Віха:         —');

        $this->assertBlocked('A-04-fourth.md:9 — [Віха] value [—] is not one of');
    }

    public function test_rule_8_an_unknown_card_in_dependencies_fails_and_adr_numbers_do_not(): void
    {
        $this->mutate('A-04-fourth.md', 'Залежності:   немає', 'Залежності:   Z-99 (потрібна), ADR 0014, docs/x.md');

        $out = $this->assertBlocked('A-04-fourth.md:11 — A-04 depends on unknown card [Z-99]');
        $this->assertStringNotContainsString('0014]', $out);
    }

    public function test_rule_9_a_dependency_cycle_fails_with_the_chain_printed(): void
    {
        $this->mutate('A-01-base.md', 'Залежності:   немає', 'Залежності:   A-03');

        $this->assertBlocked('dependency cycle: A-01 -> A-03 -> A-02 -> A-01');
    }

    public function test_rule_9_a_card_depending_on_itself_is_a_cycle(): void
    {
        $this->mutate('A-04-fourth.md', 'Залежності:   немає', 'Залежності:   A-04');

        $this->assertBlocked('dependency cycle: A-04 -> A-04');
    }

    public function test_rule_16_an_unclosed_fenced_block_fails_with_the_fence_line_named(): void
    {
        // A-04: the closing fence of the field block is removed; the only fence left is line 3.
        $this->mutate('A-04-fourth.md', "Після картки: нічого\n```\n", "Після картки: нічого\n");

        $out = $this->assertBlocked('A-04-fourth.md:3 — odd number of ``` lines (1)');
        $this->assertStringContainsString('[16] Кожен огороджений блок ``` закритий (парна кількість фенсів) (блокувальне): 1', $out);
    }

    public function test_rule_16_the_message_names_every_fence_not_only_the_first(): void
    {
        // A-01: fences at 3 and 14; an opened, never closed block in the body adds line 18.
        $this->mutate('A-01-base.md', "## Body\n", "## Body\n\n```php\nfoo();\n");

        $out = $this->assertBlocked('A-01-base.md:3 — odd number of ``` lines (3)');
        $this->assertMatchesRegularExpression('#A-01-base\.md:3, \S*A-01-base\.md:14, \S*A-01-base\.md:18\n#', $out);
    }

    public function test_rule_10_done_on_an_unfinished_dependency_warns_without_failing(): void
    {
        $this->mutate('A-02-second.md', '              ADR 0015', '              ADR 0015, A-04');

        $this->assertNotBlocked('A-02 is done, but its dependency A-04 is [todo]');
    }

    public function test_rule_8_a_token_on_a_continuation_line_of_dependencies_is_read_too(): void
    {
        $this->mutate('A-02-second.md', '              ADR 0015', '              ADR 0015, Z-99');

        $this->assertBlocked('A-02-second.md:16 — A-02 depends on unknown card [Z-99]');
    }

    public function test_rule_11_undefined_kind_and_milestone_are_counted_and_listed_without_failing(): void
    {
        $this->mutate('A-01-base.md', 'Вид:          функція', 'Вид:          невизначено');
        $this->mutate('A-03-third.md', 'Віха:         прокат', 'Віха:         невизначено');
        $this->mutate('A-03-third.md', 'Вид:          доведення', 'Вид:          невизначено');

        $out = $this->assertNotBlocked('[11a] Вид: невизначено (попередження): 2');
        $this->assertStringContainsString('[11b] Віха: невизначено (попередження): 1', $out);
        $this->assertStringContainsString('A-01: [Вид] is невизначено', $out);
        $this->assertStringContainsString('A-03: [Віха] is невизначено', $out);
    }

    public function test_rule_12_a_done_card_without_an_overview_entry_warns_and_zero_is_visible(): void
    {
        [, $out] = $this->run_();
        $this->assertStringContainsString('[12a] Картка done без запису в OVERVIEW.md (попередження): 0', $out);

        $this->mutate('OVERVIEW.md', "### A-02 — Second card · done\nText.\n", '');

        $out = $this->assertNotBlocked('[12a] Картка done без запису в OVERVIEW.md (попередження): 1');
        $this->assertStringContainsString('A-02-second.md:', $out);
        $this->assertStringContainsString('has no `### A-02` entry', $out);
    }

    public function test_rule_12_an_id_with_several_overview_entries_warns_without_failing(): void
    {
        $this->mutate('OVERVIEW.md', "### A-02 — Second card · done\n", "### A-02 — Second card · done\nText.\n\n### A-02 — Second card · done\n");

        $out = $this->assertNotBlocked('[12b] ID з кількома записами в OVERVIEW.md (попередження): 1');
        $this->assertStringContainsString('OVERVIEW.md:6 — A-02 has 2 entries in OVERVIEW.md, at lines 6, 9', $out);
    }

    public function test_rule_17_an_overview_status_that_differs_from_the_card_fails_naming_both_values(): void
    {
        $this->mutate('OVERVIEW.md', '### A-02 — Second card · done', '### A-02 — Second card · todo');

        $out = $this->assertBlocked('[17] Заголовок запису в OVERVIEW.md = Ярлик і Статус картки (блокувальне): 1');
        $this->assertStringContainsString('OVERVIEW.md:6 — A-02: OVERVIEW status [todo] != card status [done] (', $out);
        $this->assertStringContainsString('A-02-second.md:18)', $out);
    }

    public function test_rule_17_an_overview_title_that_differs_from_the_card_label_fails(): void
    {
        $this->mutate('OVERVIEW.md', '### A-01 — Base card · done', '### A-01 — Another title · done');

        $out = $this->assertBlocked('[17] Заголовок запису в OVERVIEW.md = Ярлик і Статус картки (блокувальне): 1');
        $this->assertStringContainsString('A-01: OVERVIEW title [Another title] != card Ярлик [Base card]', $out);
    }

    public function test_rule_17_a_heading_without_a_status_part_fails(): void
    {
        $this->mutate('OVERVIEW.md', '### A-01 — Base card · done', '### A-01 — Base card');

        $out = $this->assertBlocked('[17] Заголовок запису в OVERVIEW.md = Ярлик і Статус картки (блокувальне): 1');
        $this->assertStringContainsString('A-01: OVERVIEW heading has no `· status` part', $out);
    }

    public function test_rule_17_the_status_is_compared_without_the_paren_note_and_every_duplicate_entry_is_checked(): void
    {
        [$code, $out] = $this->run_();
        $this->assertSame(0, $code, $out); // A-02 is "done (частину винесено в A-03)", its entry says "done"

        $this->mutate('OVERVIEW.md', '### A-02 — Second card · done', "### A-02 — Second card · todo\nText.\n\n### A-02 — Second card · done");

        $this->assertBlocked('[17] Заголовок запису в OVERVIEW.md = Ярлик і Статус картки (блокувальне): 1');
    }

    public function test_rule_17_a_label_containing_the_dot_separator_is_split_at_the_last_one(): void
    {
        $this->mutate('A-01-base.md', 'Ярлик:        Base card', 'Ярлик:        Base · card');
        $this->mutate('README.md', '[Base card](A-01-base.md)', '[Base · card](A-01-base.md)');
        $this->mutate('OVERVIEW.md', '### A-01 — Base card · done', '### A-01 — Base · card · done');

        [$code, $out] = $this->run_();
        $this->assertSame(0, $code, $out);
    }

    public function test_rule_18_a_card_that_is_not_done_and_has_no_overview_entry_warns_without_failing(): void
    {
        [, $out] = $this->run_();
        $this->assertStringContainsString('[18] Картка не done без запису в OVERVIEW.md (попередження): 0', $out);

        $this->mutate('OVERVIEW.md', "### A-03 — Third card · todo\nText.\n", '');

        $out = $this->assertNotBlocked('[18] Картка не done без запису в OVERVIEW.md (попередження): 1');
        $this->assertStringContainsString('A-03-third.md:', $out);
        $this->assertStringContainsString('A-03 is [todo] and has no `### A-03` entry', $out);
        $this->assertStringContainsString('[12a] Картка done без запису в OVERVIEW.md (попередження): 0', $out);
    }

    public function test_rule_18_a_done_card_without_an_entry_is_reported_by_12a_only(): void
    {
        $this->mutate('OVERVIEW.md', "### A-02 — Second card · done\nText.\n", '');

        $out = $this->assertNotBlocked('[12a] Картка done без запису в OVERVIEW.md (попередження): 1');
        $this->assertStringContainsString('[18] Картка не done без запису в OVERVIEW.md (попередження): 0', $out);
    }

    /**
     * @param  list<array{0: string, 1: int, 2?: string}>  $rows  [ID, code commits, hashes]
     * @param  list<array{0: string, 1: string, 2?: string}>  $unbound  M-17: [hash, IDs, subject]
     * @param  bool  $scan  whether the file carries `!unbound-scan`; false is a file built before M-17
     */
    private function datesFile(array $rows, bool $oldFormat = false, array $unbound = [], bool $scan = true, bool $complete = true): string
    {
        $path = $this->dir.'.tsv';
        $lines = $scan ? "!unbound-scan\n" : '';
        foreach ($unbound as $u) {
            $lines .= implode("\t", ['!unbound', $u[0], $u[1], $u[2] ?? 'a subject'])."\n";
        }
        // P-207: rules 22-25 read the rows of EVERY card, so a file for these fixtures has four,
        // with the close date set exactly on the two `done` ones. A test about one card names
        // that card's row; the others are filled in unless $complete is false.
        $given = array_column($rows, 0);
        foreach (self::FIXTURE_CARDS as $id) {
            if ($complete && ! in_array($id, $given, true)) {
                $rows[] = [$id, 0];
            }
        }
        foreach ($rows as $r) {
            $closed = in_array($r[0], self::FIXTURE_DONE, true) ? '2026-09-02' : '';
            $base = [$r[0], '2026-09-01', $closed, '3'];
            $lines .= implode("\t", $oldFormat ? $base : [...$base, (string) $r[1], $r[2] ?? ''])."\n";
        }
        file_put_contents($path, $lines);

        return $path;
    }

    public function test_rule_20_a_commit_naming_a_card_in_its_subject_and_bound_to_none_is_blocking(): void
    {
        $dates = $this->datesFile(
            [['A-01', 1, 'abc1234']],
            unbound: [['def5678', 'A-03', 'feat(x): something about the thing (A-03)']],
        );
        [$code, $out] = $this->run_(['--dates' => $dates]);
        unlink($dates);

        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('[20] Коміт назвав картку в заголовку й не навʼязався до жодної (блокувальне): 1', $out);
        $this->assertStringContainsString('COMMITS.tsv:1', $out);
        $this->assertStringContainsString('def5678', $out);
        $this->assertStringContainsString('A-03', $out);
        $this->assertStringContainsString('feat(x): something about the thing (A-03)', $out);
        // The text has to say how to sign it, or the finding is a riddle.
        $this->assertStringContainsString('START of the first body line', $out);
        $this->assertStringContainsString('A-03. ...', $out);
        $this->assertStringContainsString('блокувальних розбіжностей 1;', $out);
    }

    public function test_rule_20_with_the_marker_and_nothing_found_is_a_green_zero(): void
    {
        $dates = $this->datesFile([['A-01', 1, 'abc1234']]);
        [$code, $out] = $this->run_(['--dates' => $dates]);
        unlink($dates);

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('[20] Коміт назвав картку в заголовку й не навʼязався до жодної (блокувальне): 0', $out);
    }

    public function test_rule_20_a_dates_file_built_before_the_scan_is_skipped_not_read_as_zero(): void
    {
        $dates = $this->datesFile([['A-01', 1, 'abc1234']], scan: false);
        [$code, $out] = $this->run_(['--dates' => $dates]);
        unlink($dates);

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('[20] Коміт назвав картку в заголовку й не навʼязався до жодної (блокувальне): пропущено — файл дат зібраний до M-17', $out);
    }

    public function test_rule_20_without_a_dates_file_is_skipped_with_the_reason(): void
    {
        [$code, $out] = $this->run_();

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('[20] Коміт назвав картку в заголовку й не навʼязався до жодної (блокувальне): пропущено — файл дат не передано', $out);
    }

    public function test_rule_20_a_malformed_unbound_line_is_counted_as_a_skipped_line_not_a_finding(): void
    {
        $path = $this->dir.'.tsv';
        file_put_contents($path, "!unbound-scan\n!unbound\tnot-a-hash\tA-03\tsubject\n".$this->completeRows());
        [$code, $out] = $this->run_(['--dates' => $path]);
        unlink($path);

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('[20] Коміт назвав картку в заголовку й не навʼязався до жодної (блокувальне): 0', $out);
    }

    /**
     * P-207: a dates file from raw rows `[ID, created, closed]`, so a test can break exactly one
     * column. Everything else is the known-good set of completeRows().
     *
     * @param  list<array{0: string, 1: string, 2: string}>  $rows
     */
    private function rawDates(array $rows): string
    {
        $path = $this->dir.'.tsv';
        $lines = "!unbound-scan\n";
        foreach ($rows as $row) {
            [$id, $created, $closed] = $row;
            $hashes = $row[3] ?? '';
            $count = $hashes === '' ? 0 : count(explode(',', $hashes));
            $lines .= "{$id}\t{$created}\t{$closed}\t3\t{$count}\t{$hashes}\n";
        }
        file_put_contents($path, $lines);

        return $path;
    }

    /** The good rows, with $change applied to the row of $id (null drops the row). */
    private function goodRowsWith(string $id, ?array $change): array
    {
        $rows = [['A-01', '2026-09-01', '2026-09-02'], ['A-02', '2026-09-01', '2026-09-02'], ['A-03', '2026-09-01', ''], ['A-04', '2026-09-01', '']];
        foreach ($rows as $i => $row) {
            if ($row[0] === $id) {
                $change === null ? array_splice($rows, $i, 1) : $rows[$i] = $change;
                break;
            }
        }

        return $rows;
    }

    /** @return array{0: int, 1: string} */
    private function runDates(array $rows): array
    {
        $path = $this->rawDates($rows);
        $result = $this->run_(['--dates' => $path]);
        unlink($path);

        return $result;
    }

    public function test_rule_22_a_done_card_without_a_close_date_blocks_and_the_repaired_row_does_not(): void
    {
        [$code, $out] = $this->runDates($this->goodRowsWith('A-01', ['A-01', '2026-09-01', '']));
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('[22] Картка done без дати закриття у файлі дат (блокувальне): 1', $out);
        $this->assertStringContainsString('A-01 is [done], but its row in the dates file has an empty close date', $out);
        $this->assertStringContainsString('блокувальних розбіжностей 1;', $out);

        [$code, $out] = $this->runDates($this->goodRowsWith('A-01', null) + []);
        $this->assertStringNotContainsString('[22] Картка done без дати закриття у файлі дат (блокувальне): 1', $out, 'a missing row is rule 25\'s, not 22\'s');

        [$code, $out] = $this->runDates($this->goodRowsWith('A-01', ['A-01', '2026-09-01', '2026-09-02']));
        $this->assertSame(0, $code, $out);
    }

    public function test_rule_22_zeroing_the_whole_close_date_column_blocks_every_done_card(): void
    {
        $rows = array_map(fn ($r) => [$r[0], $r[1], ''], $this->goodRowsWith('A-01', ['A-01', '2026-09-01', '2026-09-02']));
        [$code, $out] = $this->runDates($rows);

        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('[22] Картка done без дати закриття у файлі дат (блокувальне): 2', $out);
        $this->assertStringContainsString('A-01 is [done]', $out);
        $this->assertStringContainsString('A-02 is [done]', $out);
    }

    public function test_rule_23_a_card_that_is_not_done_with_a_close_date_blocks_and_a_reopen_note_exempts_it(): void
    {
        $rows = $this->goodRowsWith('A-03', ['A-03', '2026-09-01', '2026-09-03']);

        [$code, $out] = $this->runDates($rows);
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('[23] Картка не done з датою закриття (без поля «Перевідкрито») (блокувальне): 1', $out);
        $this->assertStringContainsString('A-03 is [todo], but its row has a close date (2026-09-03)', $out);

        // P-208: the note is believed only when its hash is one of the card's code commits,
        // so the row now carries one (sixth column) and the note names it.
        $rows = $this->goodRowsWith('A-03', ['A-03', '2026-09-01', '2026-09-03', 'abc1234']);
        $this->mutate('A-03-third.md', 'Статус:       todo', "Статус:       todo\nПеревідкрито: abc1234");
        [$code, $out] = $this->runDates($rows);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Перевідкрито: abc1234', file_get_contents($this->dir.'/A-03-third.md'));
    }

    /**
     * P-506: the note moved out of the status into a field of its own. Rule 23 believes the FIELD, and
     * still only when the hash is one of the card's own code commits - the note has to prove the intent,
     * not merely be present (M-17, P-208).
     */
    public function test_rule_23_believes_the_reopened_field_and_only_with_a_hash_of_the_cards_own_commits(): void
    {
        $rows = $this->goodRowsWith('A-03', ['A-03', '2026-09-01', '2026-09-03', 'abc1234']);
        $this->mutate('A-03-third.md', 'Статус:       todo', "Статус:       todo\nПеревідкрито: abc1234");

        [$code, $out] = $this->runDates($rows);
        $this->assertSame(0, $code, $out);

        $this->mutate('A-03-third.md', 'Перевідкрито: abc1234', 'Перевідкрито: 9999999');
        [$code, $out] = $this->runDates($rows);
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('reopened after [9999999]', $out);
    }

    /**
     * P-506, and the test the card called the one that must fail on the old code: once the parser reads
     * its own field, a note left in the status would look exactly as it always did and mean NOTHING.
     * A silent no-op is worse than the defect it replaced, so the old form is loud.
     */
    public function test_rule_31_the_old_note_inside_the_status_is_a_finding_that_names_the_new_place(): void
    {
        $this->mutate('A-03-third.md', 'Статус:       todo', 'Статус:       todo (перевідкрито після abc1234)');
        [$code, $out] = $this->runDates($this->goodRowsWith('A-03', ['A-03', '2026-09-01', '2026-09-03', 'abc1234']));

        $this->assertSame(1, $code, $out);
        $this->assertMatchesRegularExpression('/^\[31\] .*: 1$/m', $out);
        $this->assertStringContainsString('keeps the reopen note inside its status', $out);
        $this->assertStringContainsString('Перевідкрито:', $out, 'the finding says where to move it');
        // and it does NOT exempt rule 23 any more, which is the whole reason this rule exists
        $this->assertMatchesRegularExpression('/^\[23\] .*: 1$/m', $out);
    }

    /** P-506: one formula is red, not the channel - a parenthesised comment is still a comment. */
    public function test_a_parenthesised_comment_in_a_status_is_still_only_a_comment(): void
    {
        // A-02 carries `done (частину винесено в A-03)` in the fixtures.
        [$code, $out] = $this->run_();

        $this->assertSame(0, $code, $out);
        $this->assertMatchesRegularExpression('/^\[31\] .*: 0$/m', $out);
    }

    /** P-506: the field is optional - 541 cards have none, and rule 6 does not ask for it. */
    public function test_a_card_without_the_reopened_field_passes_rule_6(): void
    {
        $this->assertNotContains('Перевідкрито', TaskChecker::REQUIRED);

        [$code, $out] = $this->run_();

        $this->assertSame(0, $code, $out);
        $this->assertMatchesRegularExpression('/^\[6\] .*: 0$/m', $out);
        foreach (glob($this->dir.'/A-0*.md') as $file) {
            $this->assertStringNotContainsString('Перевідкрито', (string) file_get_contents($file));
        }
    }

    /**
     * P-506: the test for something that could not exist before. The accident of 26.10 was a status
     * change carrying the evidence away with it; now the field is somewhere else, so the same edit
     * leaves it standing.
     */
    public function test_changing_the_status_no_longer_destroys_the_evidence_of_a_deliberate_reopen(): void
    {
        $rows = $this->goodRowsWith('A-03', ['A-03', '2026-09-01', '2026-09-03', 'abc1234']);
        $this->mutate('A-03-third.md', 'Статус:       todo', "Статус:       todo\nПеревідкрито: abc1234");
        [$code, $out] = $this->runDates($rows);
        $this->assertSame(0, $code, $out);

        // the very edit that cost both sessions 36 minutes - a status rewritten in one line
        $this->mutate('A-03-third.md', 'Статус:       todo', 'Статус:       in progress');
        $this->mutate('README.md', '| A-03 | [Third card](A-03-third.md) | сесія на сервері | todo |', '| A-03 | [Third card](A-03-third.md) | сесія на сервері | in progress |');
        $this->mutate('OVERVIEW.md', '### A-03 — Third card · todo', '### A-03 — Third card · in progress');

        [$code, $out] = $this->runDates($rows);
        $this->assertSame(0, $code, $out, 'the field survived the status change, so the reopen is still explained');
        $this->assertStringContainsString('Перевідкрито: abc1234', (string) file_get_contents($this->dir.'/A-03-third.md'));
    }

    public function test_rule_23_a_reopen_note_naming_an_invented_hash_blocks_and_names_what_was_found(): void
    {
        $this->mutate('A-03-third.md', 'Статус:       todo', "Статус:       todo\nПеревідкрито: 9999999");
        [$code, $out] = $this->runDates($this->goodRowsWith('A-03', ['A-03', '2026-09-01', '2026-09-03', 'abc1234']));

        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('[23] Картка не done з датою закриття (без поля «Перевідкрито») (блокувальне): 1', $out);
        $this->assertStringContainsString('reopened after [9999999]', $out);
        $this->assertStringContainsString('abc1234', $out);
    }

    public function test_rule_23_short_and_full_forms_of_the_hash_are_both_accepted(): void
    {
        $full = 'abc1234def5678abc1234def5678abc1234def56';
        // Full in the note, short in the column, and the other way round; the last pair is a column
        // hash shorter than the seven characters the comparison looks at (only one arm of it passes).
        foreach ([[$full, 'abc1234'], ['abc1234', $full], [strtoupper(substr($full, 0, 9)), 'abc1234def'], ['abc1234', 'abc12']] as [$note, $column]) {
            $this->mutate('A-03-third.md', 'Статус:       todo', "Статус:       todo\nПеревідкрито: {$note}");
            [$code, $out] = $this->runDates($this->goodRowsWith('A-03', ['A-03', '2026-09-01', '2026-09-03', $column]));
            $this->assertSame(0, $code, "note {$note} against column {$column}: {$out}");
            file_put_contents($this->dir.'/A-03-third.md', str_replace("Статус:       todo\nПеревідкрито: {$note}", 'Статус:       todo', file_get_contents($this->dir.'/A-03-third.md')));
        }
    }

    public function test_rule_23_a_reopen_note_on_a_card_with_no_code_commit_blocks_and_says_why(): void
    {
        // 47 of 212 closed cards (2026-10-11) have an empty sixth column: nothing for a note to name.
        $this->mutate('A-03-third.md', 'Статус:       todo', "Статус:       todo\nПеревідкрито: abc1234");
        [$code, $out] = $this->runDates($this->goodRowsWith('A-03', ['A-03', '2026-09-01', '2026-09-03']));

        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('[23] Картка не done з датою закриття (без поля «Перевідкрито») (блокувальне): 1', $out);
        $this->assertStringContainsString('has no commit with code', $out);
    }

    public function test_rule_23_a_done_card_with_a_comment_and_a_close_date_is_not_its_business(): void
    {
        $this->mutate('A-01-base.md', 'Статус:       done', 'Статус:       done (пункт 3 винесено в A-04)');
        [$code, $out] = $this->runDates($this->goodRowsWith('A-01', ['A-01', '2026-09-01', '2026-09-02']));
        $this->assertSame(0, $code, $out);
    }

    public function test_rule_23_a_note_that_is_not_the_reopen_wording_does_not_exempt(): void
    {
        $this->mutate('A-03-third.md', 'Статус:       todo', 'Статус:       todo (чекає на власника)');
        [$code, $out] = $this->runDates($this->goodRowsWith('A-03', ['A-03', '2026-09-01', '2026-09-03']));

        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('[23] Картка не done з датою закриття (без поля «Перевідкрито») (блокувальне): 1', $out);
    }

    public function test_rule_24_a_close_date_before_the_date_the_card_appeared_blocks_and_the_same_day_does_not(): void
    {
        [$code, $out] = $this->runDates($this->goodRowsWith('A-01', ['A-01', '2026-09-05', '2026-09-04']));
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('[24] Дата закриття раніша за дату появи картки (блокувальне): 1', $out);
        $this->assertStringContainsString('A-01: close date 2026-09-04 is earlier than the date the card appeared 2026-09-05', $out);

        [$code, $out] = $this->runDates($this->goodRowsWith('A-01', ['A-01', '2026-09-05', '2026-09-05']));
        $this->assertSame(0, $code, $out);
    }

    public function test_rule_25_a_card_without_a_row_blocks(): void
    {
        [$code, $out] = $this->runDates($this->goodRowsWith('A-04', null));

        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('[25] Картка <-> рядок файлу дат, обидва напрямки (блокувальне): 1', $out);
        $this->assertStringContainsString('card A-04 has no row in the dates file', $out);
    }

    public function test_rule_25_a_row_without_a_card_blocks(): void
    {
        [$code, $out] = $this->runDates([...$this->goodRowsWith('A-04', ['A-04', '2026-09-01', '']), ['A-99', '2026-09-01', '']]);

        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('[25] Картка <-> рядок файлу дат, обидва напрямки (блокувальне): 1', $out);
        $this->assertStringContainsString('the dates file has a row for [A-99], which is not a card', $out);
    }

    public function test_rules_22_to_25_do_not_depend_on_the_order_of_the_rows(): void
    {
        $rows = array_reverse($this->goodRowsWith('A-01', ['A-01', '2026-09-01', '2026-09-02']));
        [$code, $out] = $this->runDates($rows);

        $this->assertSame(0, $code, $out);
    }

    public function test_rules_22_to_25_are_skipped_without_a_dates_file_and_say_why(): void
    {
        [$code, $out] = $this->run_();

        $this->assertSame(0, $code, $out);
        foreach (['22', '23', '24', '25'] as $rule) {
            $this->assertMatchesRegularExpression('/^\['.$rule.'\] .*\(блокувальне\): пропущено — файл дат не передано/m', $out);
        }
    }

    public function test_write_board_is_refused_while_the_dates_file_disagrees_with_the_cards_and_touches_nothing(): void
    {
        copy(self::FIXTURES.'/write/README.input.md', $this->dir.'/README.md');
        $before = file_get_contents($this->dir.'/README.md');
        $path = $this->rawDates($this->goodRowsWith('A-01', ['A-01', '2026-09-01', '']));
        file_put_contents($path, "# built 2026-10-03T10:00:00+02:00 HEAD abc1234\n".file_get_contents($path));

        [$code, $out] = $this->run_(['--write' => true, '--board' => true, '--dates' => $path]);
        unlink($path);

        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('--write --board is refused: the dates file does not agree with the cards', $out);
        $this->assertStringNotContainsString('Board regenerated', $out);
        $this->assertSame($before, file_get_contents($this->dir.'/README.md'));
        $this->assertFileDoesNotExist($this->dir.'/DATES.tsv');

        // P-505: this is the rule 22 arm of the veto, and the message now names three rules, not four,
        // and says why the fourth is missing - so nobody reads the absence as an oversight and "fixes" it.
        $this->assertStringContainsString('of rules 22, 24, 25', $out);
        $this->assertStringNotContainsString('22, 23, 24, 25', $out);
        $this->assertStringContainsString('Rule 23 is NOT among these on purpose', $out);
    }

    /**
     * P-505, ADR 0038, and the case that card was written for: 26.10 a status change took the reopen note
     * with it, rule 23 went red, and for 36 minutes NEITHER session could write the board - while two cards
     * the owner had just closed went on showing `review`. The file was sound the whole time. Now the write
     * goes through, the closed card is shown closed, and the disputed row carries a mark instead.
     */
    public function test_write_board_goes_through_while_a_card_is_red_under_rule_23_and_marks_that_row(): void
    {
        copy(self::FIXTURES.'/write/README.input.md', $this->dir.'/README.md');
        $path = $this->rawDates($this->goodRowsWith('A-03', ['A-03', '2026-09-01', '2026-09-03']));
        file_put_contents($path, "# built 2026-10-03T10:00:00+02:00 HEAD abc1234\n".file_get_contents($path));

        [$code, $out] = $this->run_(['--write' => true, '--board' => true, '--dates' => $path]);
        unlink($path);

        $this->assertSame(1, $code, $out, 'rule 23 is blocking still: the gate before a push does not soften');
        $this->assertStringContainsString('[23] ', $out);
        $this->assertStringContainsString('Board regenerated', $out);

        $board = (string) file_get_contents($this->dir.'/README.md');
        $this->assertMatchesRegularExpression('/\| A-01 \|.*\| done \|/', $board, 'the closed card is shown closed - the 36 minutes of P-505');
        $this->assertMatchesRegularExpression('/\| A-03 \|.*\| todo '.preg_quote(TaskBoardWriter::DISPUTED_MARK, '/').' 23 \|/u', $board, 'and the disputed row says which rule disputes it');
        $this->assertStringContainsString('**Спірних рядків: 1**', $board);

        // The mark is presentation: rule 4 compares the card's status with the board's and must stay green.
        [$code, $out] = $this->run_(['--dates' => $this->rawDates($this->goodRowsWith('A-03', ['A-03', '2026-09-01', '2026-09-03']))]);
        $this->assertStringContainsString('[4] Заголовок, Виконавець і Статус на дошці', $out);
        $this->assertMatchesRegularExpression('/^\[4\] .*: 0$/m', $out, 'the mark does not look like a status to rule 4');
        unlink($this->dir.'.tsv');
    }

    /** P-505: the number above the table is the number of marked rows, and it leaves when they do. */
    public function test_the_note_above_the_board_counts_the_disputed_rows_and_goes_when_there_are_none(): void
    {
        copy(self::FIXTURES.'/write/README.input.md', $this->dir.'/README.md');
        $two = [['A-01', '2026-09-01', '2026-09-02'], ['A-02', '2026-09-01', '2026-09-02'], ['A-03', '2026-09-01', '2026-09-03'], ['A-04', '2026-09-01', '2026-09-04']];
        $path = $this->rawDates($two);
        file_put_contents($path, "# built 2026-10-03T10:00:00+02:00 HEAD abc1234\n".file_get_contents($path));
        $this->run_(['--write' => true, '--board' => true, '--dates' => $path]);

        $board = (string) file_get_contents($this->dir.'/README.md');
        $this->assertStringContainsString('**Спірних рядків: 2**', $board);
        $this->assertSame(2, substr_count($board, TaskBoardWriter::DISPUTED_MARK.' 23'));

        // The same board written from a sound file: the note of the previous run is taken off, not doubled.
        $path = $this->rawDates([['A-01', '2026-09-01', '2026-09-02'], ['A-02', '2026-09-01', '2026-09-02'], ['A-03', '2026-09-01', ''], ['A-04', '2026-09-01', '']]);
        file_put_contents($path, "# built 2026-10-04T10:00:00+02:00 HEAD abc1234\n".file_get_contents($path));
        [$code, $out] = $this->run_(['--write' => true, '--board' => true, '--dates' => $path]);
        unlink($path);

        $this->assertSame(0, $code, $out);
        $board = (string) file_get_contents($this->dir.'/README.md');
        $this->assertStringNotContainsString('Спірних рядків', $board, 'zero is not printed, and the old line does not stay');
        $this->assertStringNotContainsString(TaskBoardWriter::DISPUTED_MARK, $board);
    }

    /** P-505: rule 24 keeps its veto - under it the dates file itself is in doubt, and a file that lies damages every row. */
    public function test_write_board_is_still_refused_while_rule_24_is_red(): void
    {
        copy(self::FIXTURES.'/write/README.input.md', $this->dir.'/README.md');
        $before = (string) file_get_contents($this->dir.'/README.md');
        $path = $this->rawDates($this->goodRowsWith('A-01', ['A-01', '2026-09-05', '2026-09-02']));
        file_put_contents($path, "# built 2026-10-03T10:00:00+02:00 HEAD abc1234\n".file_get_contents($path));

        [$code, $out] = $this->run_(['--write' => true, '--board' => true, '--dates' => $path]);
        unlink($path);

        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('--write --board is refused', $out);
        $this->assertStringNotContainsString('Board regenerated', $out);
        $this->assertSame($before, (string) file_get_contents($this->dir.'/README.md'));
    }

    /** P-505: rule 25 keeps its veto too - a card with no row at all says the file is incomplete, not that a card lies. */
    public function test_write_board_is_still_refused_while_rule_25_is_red(): void
    {
        copy(self::FIXTURES.'/write/README.input.md', $this->dir.'/README.md');
        $before = (string) file_get_contents($this->dir.'/README.md');
        $path = $this->rawDates($this->goodRowsWith('A-04', null));
        file_put_contents($path, "# built 2026-10-03T10:00:00+02:00 HEAD abc1234\n".file_get_contents($path));

        [$code, $out] = $this->run_(['--write' => true, '--board' => true, '--dates' => $path]);
        unlink($path);

        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('--write --board is refused', $out);
        $this->assertStringNotContainsString('Board regenerated', $out);
        $this->assertSame($before, (string) file_get_contents($this->dir.'/README.md'));
    }

    public function test_rule_19_a_todo_card_with_a_code_commit_fails_naming_the_commit(): void
    {
        $dates = $this->datesFile([['A-03', 1, 'abc1234']]);
        [$code, $out] = $this->run_(['--dates' => $dates]);
        unlink($dates);

        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('[19] Картка todo без коміта з кодом, що відкривається її ID (блокувальне): 1', $out);
        $this->assertStringContainsString('A-03-third.md:', $out);
        $this->assertStringContainsString('A-03 is [todo], but main already has 1 commit(s)', $out);
        $this->assertStringContainsString('abc1234', $out);
        $this->assertStringContainsString('блокувальних розбіжностей 1;', $out);
    }

    public function test_rule_19_a_card_reopened_after_a_commit_it_names_is_not_a_finding(): void
    {
        // M-18: P-140 was reopened on purpose after a761626 landed, and the board went red by
        // design. The note is believed because the hash is one of the commits the rule found.
        $this->mutate('A-03-third.md', 'Статус:       todo', "Статус:       todo\nПеревідкрито: abc1234");
        $dates = $this->datesFile([['A-03', 1, 'abc1234']]);
        [$code, $out] = $this->run_(['--dates' => $dates]);
        unlink($dates);

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('[19] Картка todo без коміта з кодом, що відкривається її ID (блокувальне): 0', $out);
    }

    public function test_rule_19_a_reopen_note_naming_a_commit_nobody_found_is_a_finding(): void
    {
        $this->mutate('A-03-third.md', 'Статус:       todo', "Статус:       todo\nПеревідкрито: 9999999");
        $dates = $this->datesFile([['A-03', 1, 'abc1234']]);
        [$code, $out] = $this->run_(['--dates' => $dates]);
        unlink($dates);

        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('[19] Картка todo без коміта з кодом, що відкривається її ID (блокувальне): 1', $out);
        $this->assertStringContainsString('reopened after [9999999]', $out);
        // The text has to name what was actually found, or the note cannot be corrected.
        $this->assertStringContainsString('abc1234', $out);
    }

    public function test_rule_19_a_parenthesised_comment_that_is_not_a_reopen_note_still_finds(): void
    {
        $this->mutate('A-03-third.md', 'Статус:       todo', 'Статус:       todo (половину винесено в A-04)');
        $dates = $this->datesFile([['A-03', 1, 'abc1234']]);
        [$code, $out] = $this->run_(['--dates' => $dates]);
        unlink($dates);

        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('A-03 is [todo], but main already has 1 commit(s)', $out);
        $this->assertStringContainsString('Перевідкрито:', $out, 'the finding says how to mark a deliberate reopen - P-506: in a field of its own');
    }

    public function test_rule_19_a_reopen_note_without_a_hash_is_not_believed(): void
    {
        $this->mutate('A-03-third.md', 'Статус:       todo', "Статус:       todo\nПеревідкрито: після ревʼю");
        $dates = $this->datesFile([['A-03', 1, 'abc1234']]);
        [$code, $out] = $this->run_(['--dates' => $dates]);
        unlink($dates);

        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('A-03 is [todo], but main already has 1 commit(s)', $out);
    }

    public function test_rule_19_a_done_card_with_a_comment_behaves_as_before(): void
    {
        $this->mutate('A-01-base.md', 'Статус:       done', 'Статус:       done (пункт 3 винесено в A-04)');
        $dates = $this->datesFile([['A-01', 4, 'a,b,c,d']]);
        [$code, $out] = $this->run_(['--dates' => $dates]);
        unlink($dates);

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('[19] Картка todo без коміта з кодом, що відкривається її ID (блокувальне): 0', $out);
    }

    public function test_rule_19_a_todo_card_known_only_from_docs_commits_passes(): void
    {
        $dates = $this->datesFile([['A-03', 0], ['A-04', 0], ['A-01', 0]]);
        [$code, $out] = $this->run_(['--dates' => $dates]);
        unlink($dates);

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('(блокувальне): 0', $out);
        $this->assertStringContainsString('[19] Картка todo без коміта з кодом, що відкривається її ID (блокувальне): 0', $out);
    }

    public function test_rule_19_only_todo_is_checked_a_done_card_with_code_is_the_normal_case(): void
    {
        $dates = $this->datesFile([['A-01', 4, 'a,b,c,d'], ['A-02', 1, 'e']]);
        [$code, $out] = $this->run_(['--dates' => $dates]);
        unlink($dates);

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('[19] Картка todo без коміта з кодом, що відкривається її ID (блокувальне): 0', $out);
    }

    public function test_rule_19_a_todo_card_with_no_row_in_the_dates_file_is_passed_over(): void
    {
        $dates = $this->datesFile([['A-01', 0]]);
        [$code, $out] = $this->run_(['--dates' => $dates]);
        unlink($dates);

        $this->assertSame(0, $code, $out);
    }

    public function test_rule_19_without_a_dates_file_is_printed_as_skipped_with_the_reason_and_does_not_fail(): void
    {
        [$code, $out] = $this->run_();

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('[19] Картка todo без коміта з кодом, що відкривається її ID (блокувальне): пропущено — файл дат не передано', $out);
    }

    public function test_rule_19_an_unreadable_dates_file_is_skipped_with_the_reason(): void
    {
        [$code, $out] = $this->run_(['--dates' => $this->dir.'/no-such.tsv']);

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('(блокувальне): пропущено — файл дат [', $out);
        $this->assertStringContainsString('не читається', $out);
    }

    public function test_rule_19_a_dates_file_in_the_old_four_column_format_is_skipped_not_read_as_zero_commits(): void
    {
        $dates = $this->datesFile([['A-03', 0]], oldFormat: true);
        [$code, $out] = $this->run_(['--dates' => $dates]);
        unlink($dates);

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('(блокувальне): пропущено — файл дат у старому форматі', $out);
    }

    public function test_rule_13_cards_in_review_and_in_progress_are_listed_without_failing(): void
    {
        $this->makeFourthReview(withOwnerCheck: true);
        $this->mutate('A-03-third.md', 'Статус:       todo', 'Статус:       in progress (half)');
        $this->mutate('README.md', 'сесія на сервері | todo', 'сесія на сервері | in progress');
        $this->mutate('OVERVIEW.md', '### A-03 — Third card · todo', '### A-03 — Third card · in progress');

        $out = $this->assertNotBlocked('[13] Чекає на людину (review, in progress) (попередження): 2');
        $this->assertStringContainsString('A-04 is [review]', $out);
        $this->assertStringContainsString('A-03 is [in progress]', $out);
    }

    public function test_rule_21_a_review_card_without_the_owner_check_section_blocks(): void
    {
        $this->makeFourthReview(withOwnerCheck: false);

        $out = $this->assertBlocked('A-04 is [review] and has no [## Перевірка власником] section');
        $this->assertStringContainsString('A-04-fourth.md:', $out);
        $this->assertStringContainsString('[21] Картка review без непорожнього розділу', $out);
    }

    public function test_rule_21_a_review_card_with_the_section_passes(): void
    {
        $this->makeFourthReview(withOwnerCheck: true);

        $this->assertNotBlocked('[21] Картка review без непорожнього розділу «Перевірка власником» (блокувальне): 0');
    }

    public function test_rule_21_a_note_in_the_status_does_not_exempt_a_review_card(): void
    {
        $this->makeFourthReview(withOwnerCheck: false);
        $this->mutate('A-04-fourth.md', 'Статус:       review', 'Статус:       review (чекає на погляд)');

        $this->assertBlocked('A-04 is [review] and has no');
    }

    /** @return array<string, array{0: string}> */
    public static function emptySections(): array
    {
        return [
            'heading and nothing' => ["## Перевірка власником\n"],
            'heading and blank lines' => ["## Перевірка власником\n\n   \n\n"],
            'heading and an html comment' => ["## Перевірка власником\n\n<!-- де й що -->\n"],
            'heading then the next section' => ["## Перевірка власником\n\n## Промпт для запуску\n\nтекст\n"],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('emptySections')]
    public function test_rule_21_an_empty_section_is_the_same_defect_as_a_missing_one(string $section): void
    {
        $this->makeFourthReview(withOwnerCheck: true, section: $section);

        $this->assertBlocked('A-04 is [review] and its [## Перевірка власником] section is empty');
    }

    /** @return array<string, array{0: string}> */
    public static function notASection(): array
    {
        return [
            'a deeper heading' => ["### Перевірка власником\n\nтекст\n"],
            'inside a code fence' => ["```\n## Перевірка власником\n\nтекст\n```\n"],
            'a mention in prose' => ["Перевірка власником у браузері — той самий пункт.\n"],
            'another title' => ["## Перевірка власником картки\n\nтекст\n"],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('notASection')]
    public function test_rule_21_only_the_second_level_heading_counts(string $section): void
    {
        $this->makeFourthReview(withOwnerCheck: true, section: $section);

        $this->assertBlocked('A-04 is [review] and has no [## Перевірка власником] section');
    }

    public function test_rule_21_a_subheading_inside_the_section_is_part_of_it(): void
    {
        $this->makeFourthReview(withOwnerCheck: true, section: "## Перевірка власником\n\n### Деталі\n\n**Де:** `/admin/x`\n");

        $this->assertNotBlocked('[21] Картка review без непорожнього розділу «Перевірка власником» (блокувальне): 0');
    }

    public function test_rule_21_asks_nothing_of_todo_and_done_cards(): void
    {
        // A-01 and A-02 are done, A-03 and A-04 are todo: none has the section, and the set is green.
        $this->assertNotBlocked('[21] Картка review без непорожнього розділу «Перевірка власником» (блокувальне): 0');
    }

    public function test_rule_14_a_return_card_without_a_card_in_dependencies_is_counted_without_failing(): void
    {
        $this->mutate('A-03-third.md', 'Залежності:   A-02', 'Залежності:   ADR 0014, немає');

        $out = $this->assertNotBlocked('[14] доведення / дефект без картки в Залежності (попередження): 1');
        $this->assertStringContainsString('A-03-third.md:11 — A-03 is [доведення]', $out);
    }

    public function test_rule_15_empty_retro_is_counted_and_listed_without_failing_and_zero_is_visible(): void
    {
        $out = $this->assertNotBlocked('[15] Порожнє «Після картки» (попередження): 0');
        $this->assertStringContainsString('попереджень 0', $out);

        // A-02: the field is present with an empty value. A-03: the line is gone altogether.
        $this->mutate('A-02-second.md', 'Після картки: нічого', 'Після картки:');
        $this->mutate('A-03-third.md', "Після картки: нічого\n", '');

        $out = $this->assertNotBlocked('[15] Порожнє «Після картки» (попередження): 2');
        $this->assertStringContainsString('A-02-second.md:19 — A-02 has an empty [Після картки]', $out);
        $this->assertStringContainsString('A-03-third.md:3 — A-03 has an empty [Після картки]', $out);
        $this->assertStringNotContainsString('A-01 has an empty', $out);
        $this->assertStringNotContainsString('A-04 has an empty', $out);
        $this->assertStringContainsString('попереджень 2', $out);
    }

    /**
     * P-413: rule 15 is bounded by the CLOSE date from the dates file, never by editing a card. The
     * fixture's two done cards are closed 2026-09-02, before the border (TaskChecker::RETRO_RULE_FROM).
     */
    public function test_rule_15_does_not_count_a_card_closed_before_the_border_but_shows_how_many_it_skipped(): void
    {
        $this->mutate('A-02-second.md', 'Після картки: нічого', 'Після картки:');
        $this->mutate('A-03-third.md', "Після картки: нічого\n", '');

        $dates = $this->datesFile([['A-01', 0]]);
        [$code, $out] = $this->run_(['--dates' => $dates]);
        unlink($dates);

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('[15] Порожнє «Після картки» (попередження): 1', $out);
        $this->assertStringNotContainsString('A-02 has an empty', $out);
        $this->assertStringContainsString('A-03 has an empty', $out);
        $this->assertStringContainsString('написаних до правила (закритих до '.TaskChecker::RETRO_RULE_FROM.'): 1', $out);
    }

    public function test_rule_15_still_counts_a_card_closed_on_or_after_the_border(): void
    {
        $this->mutate('A-02-second.md', 'Після картки: нічого', 'Після картки:');

        $dates = $this->datesFile([['A-01', 0]]);
        file_put_contents($dates, preg_replace('/^(A-02\t\S+\t)\S+/m', '${1}'.TaskChecker::RETRO_RULE_FROM, file_get_contents($dates)));
        [$code, $out] = $this->run_(['--dates' => $dates]);
        unlink($dates);

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('[15] Порожнє «Після картки» (попередження): 1', $out);
        $this->assertStringContainsString('A-02 has an empty', $out);
        $this->assertStringContainsString('(закритих до '.TaskChecker::RETRO_RULE_FROM.'): 0', $out);
    }

    public function test_rule_15_without_a_dates_file_counts_every_card_and_says_the_border_was_not_applied(): void
    {
        $this->mutate('A-02-second.md', 'Після картки: нічого', 'Після картки:');

        $out = $this->assertNotBlocked('[15] Порожнє «Після картки» (попередження): 1');
        $this->assertStringContainsString('A-02 has an empty', $out);
        $this->assertStringContainsString('межа за датою не застосована', $out);
    }

    public function test_write_regenerates_the_table_byte_for_byte_and_keeps_the_rest_of_the_file(): void
    {
        copy(self::FIXTURES.'/write/README.input.md', $this->dir.'/README.md');

        [$code, $out] = $this->run_(['--write' => true]);

        $this->assertSame(0, $code, $out);
        $this->assertSame(file_get_contents(self::FIXTURES.'/write/README.expected.md'), file_get_contents($this->dir.'/README.md'));

        // Running it again changes nothing.
        $this->run_(['--write' => true]);
        $this->assertSame(file_get_contents(self::FIXTURES.'/write/README.expected.md'), file_get_contents($this->dir.'/README.md'));
    }

    public function test_rule_4_a_board_title_that_differs_from_the_card_label_fails(): void
    {
        $this->mutate('README.md', '[Fourth card](A-04-fourth.md)', '[Fourth card, renamed](A-04-fourth.md)');

        $this->assertBlocked('README.md:8 — A-04: board title [Fourth card, renamed] != card Ярлик [Fourth card] (');
    }

    public function test_rule_4_the_board_title_is_compared_to_the_label_not_to_the_name(): void
    {
        // Назва differs from Ярлик, the board carries Ярлик: green.
        $this->mutate('A-04-fourth.md', 'Назва:        Fourth card', 'Назва:        A long statement about the fourth card');

        [$code, $out] = $this->run_();
        $this->assertSame(0, $code, $out);

        // The board carrying Назва instead is a mismatch.
        $this->mutate('README.md', '[Fourth card](A-04-fourth.md)', '[A long statement about the fourth card](A-04-fourth.md)');
        $this->assertBlocked('README.md:8 — A-04: board title [A long statement about the fourth card] != card Ярлик [Fourth card]');
    }

    public function test_label_is_required_and_is_reported_by_rule_6(): void
    {
        $this->mutate('A-04-fourth.md', "Ярлик:        Fourth card\n", '');

        $this->assertBlocked('A-04-fourth.md:3 — required field [Ярлик] is missing');
    }

    public function test_label_may_continue_on_an_indented_line_and_is_joined_with_a_space(): void
    {
        $this->mutate('A-04-fourth.md', 'Ярлик:        Fourth card', "Ярлик:        Fourth\n              short");
        $this->mutate('OVERVIEW.md', '### A-04 — Fourth card · todo', '### A-04 — Fourth short · todo');
        copy(self::FIXTURES.'/write/README.input.md', $this->dir.'/README.md');

        [$code, $out] = $this->run_(['--write' => true]);

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('| A-04 | [Fourth short](A-04-fourth.md) | porter | todo |', file_get_contents($this->dir.'/README.md'));
    }

    public function test_write_takes_the_board_title_from_the_label_verbatim_and_never_from_the_name(): void
    {
        $this->mutate('A-04-fourth.md', 'Назва:        Fourth card', 'Назва:        A long statement about the fourth card');
        $this->mutate('A-04-fourth.md', 'Ярлик:        Fourth card', 'Ярлик:        Fourth, verbatim (2)');
        $this->mutate('OVERVIEW.md', '### A-04 — Fourth card · todo', '### A-04 — Fourth, verbatim (2) · todo');
        copy(self::FIXTURES.'/write/README.input.md', $this->dir.'/README.md');

        [$code, $out] = $this->run_(['--write' => true]);
        $board = file_get_contents($this->dir.'/README.md');

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('| A-04 | [Fourth, verbatim (2)](A-04-fourth.md) | porter | todo |', $board);
        $this->assertStringNotContainsString('A long statement', $board);
    }

    public function test_the_required_fields_in_code_match_the_bold_line_of_template_md(): void
    {
        $template = file_get_contents(base_path('docs/tasks/TEMPLATE.md'));
        $documented = TaskTemplate::requiredFields($template);

        $this->assertNotSame([], $documented, 'TEMPLATE.md lost its "**Обовʼязкові поля:**" line');
        $this->assertSame($documented, TaskChecker::REQUIRED);
        foreach (['Контекст', 'Межі', 'Готово, коли'] as $optional) {
            $this->assertNotContains($optional, TaskChecker::REQUIRED);
        }
    }

    public function test_write_on_the_real_docs_tasks_is_refused_without_board(): void
    {
        $readme = base_path('docs/tasks/README.md');
        $before = hash_file('sha256', $readme);

        $code = Artisan::call('docs:tasks:check', ['--write' => true]);
        $out = Artisan::output();

        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('--board', $out);
        $this->assertStringContainsString('refused', $out);
        $this->assertSame($before, hash_file('sha256', $readme));
    }

    public function test_write_with_path_on_a_fixture_works_without_board(): void
    {
        copy(self::FIXTURES.'/write/README.input.md', $this->dir.'/README.md');

        [$code, $out] = $this->run_(['--write' => true]);

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Board regenerated', $out);
    }

    public function test_m07_write_board_without_dates_fails_and_says_how_to_build_the_file(): void
    {
        copy(self::FIXTURES.'/write/README.input.md', $this->dir.'/README.md');
        $before = file_get_contents($this->dir.'/README.md');

        [$code, $out] = $this->run_(['--write' => true, '--board' => true]);

        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('tools/task-dates.sh', $out);
        $this->assertStringContainsString('--dates=', $out);
        $this->assertStringNotContainsString('Board regenerated', $out);
        $this->assertSame($before, file_get_contents($this->dir.'/README.md'));
    }

    public function test_m07_write_board_with_an_unreadable_dates_file_fails_too(): void
    {
        copy(self::FIXTURES.'/write/README.input.md', $this->dir.'/README.md');

        [$code, $out] = $this->run_(['--write' => true, '--board' => true, '--dates' => $this->dir.'/no-such.tsv']);

        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('не читається', $out);
        $this->assertStringNotContainsString('Board regenerated', $out);
    }

    public function test_m07_write_board_with_dates_works_as_before(): void
    {
        copy(self::FIXTURES.'/write/README.input.md', $this->dir.'/README.md');
        $dates = $this->datesFile([['A-03', 0]]);

        [$code, $out] = $this->run_(['--write' => true, '--board' => true, '--dates' => $dates]);
        unlink($dates);

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Board regenerated', $out);
        $this->assertSame(file_get_contents(self::FIXTURES.'/write/README.expected.md'), file_get_contents($this->dir.'/README.md'));
    }

    public function test_m07_a_run_without_write_and_without_dates_still_works(): void
    {
        [$code, $out] = $this->run_();

        $this->assertSame(0, $code, $out);
    }

    public function test_m07_the_summary_names_the_skipped_rule_and_says_the_check_is_incomplete(): void
    {
        [, $out] = $this->run_();

        $this->assertStringContainsString('прочитано 4 карток; блокувальних розбіжностей 0 із 31 правил; 6 пропущено (перевірка неповна); попереджень 0', $out);
    }

    public function test_m07_the_summary_does_not_mention_skipping_when_nothing_is_skipped(): void
    {
        $dates = $this->datesFile([['A-01', 0]]);
        [, $out] = $this->run_(['--dates' => $dates]);
        unlink($dates);

        $this->assertStringContainsString('прочитано 4 карток; блокувальних розбіжностей 0; попереджень 0', $out);
        $this->assertStringNotContainsString('із 19 правил', $out);
        $this->assertStringNotContainsString('неповна', $out);
    }

    /** Four well-formed rows, one per fixture card (P-207). */
    private function completeRows(): string
    {
        $out = '';
        foreach (self::FIXTURE_CARDS as $id) {
            $closed = in_array($id, self::FIXTURE_DONE, true) ? '2026-09-02' : '';
            $out .= "{$id}\t2026-09-01\t{$closed}\t3\t0\t\n";
        }

        return $out;
    }

    /** M-10: a dates file with a `# built` stamp, written to $path. */
    private function stampedDates(string $path, string $built): string
    {
        file_put_contents($path, "# built {$built} HEAD abc1234\n".$this->completeRows());

        return $path;
    }

    public function test_m10_write_board_with_dates_also_updates_dates_tsv(): void
    {
        copy(self::FIXTURES.'/write/README.input.md', $this->dir.'/README.md');
        $this->stampedDates($this->dir.'/DATES.tsv', '2026-10-01T10:00:00+02:00');
        $given = $this->stampedDates($this->dir.'.tsv', '2026-10-03T10:00:00+02:00');

        [$code, $out] = $this->run_(['--write' => true, '--board' => true, '--dates' => $given]);

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Board regenerated', $out);
        $this->assertStringContainsString('Dates updated', $out);
        $this->assertSame(file_get_contents($given), file_get_contents($this->dir.'/DATES.tsv'));
        unlink($given);
    }

    public function test_m10_write_board_creates_dates_tsv_when_there_is_none(): void
    {
        copy(self::FIXTURES.'/write/README.input.md', $this->dir.'/README.md');
        $given = $this->stampedDates($this->dir.'.tsv', '2026-10-03T10:00:00+02:00');

        [$code, $out] = $this->run_(['--write' => true, '--board' => true, '--dates' => $given]);

        $this->assertSame(0, $code, $out);
        $this->assertSame(file_get_contents($given), file_get_contents($this->dir.'/DATES.tsv'));
        unlink($given);
    }

    public function test_m10_a_run_without_write_does_not_touch_dates_tsv(): void
    {
        $this->stampedDates($this->dir.'/DATES.tsv', '2026-10-01T10:00:00+02:00');
        $before = file_get_contents($this->dir.'/DATES.tsv');
        $given = $this->stampedDates($this->dir.'.tsv', '2026-10-03T10:00:00+02:00');

        [$code, $out] = $this->run_(['--dates' => $given]);
        $this->assertSame(0, $code, $out);
        $this->assertSame($before, file_get_contents($this->dir.'/DATES.tsv'));

        // --board alone (no --write) is a check too.
        $this->run_(['--board' => true, '--dates' => $given]);
        $this->assertSame($before, file_get_contents($this->dir.'/DATES.tsv'));
        unlink($given);
    }

    public function test_m10_write_without_board_on_a_fixture_does_not_touch_dates_tsv(): void
    {
        copy(self::FIXTURES.'/write/README.input.md', $this->dir.'/README.md');
        $this->stampedDates($this->dir.'/DATES.tsv', '2026-10-01T10:00:00+02:00');
        $before = file_get_contents($this->dir.'/DATES.tsv');
        $given = $this->stampedDates($this->dir.'.tsv', '2026-10-03T10:00:00+02:00');

        $this->run_(['--write' => true, '--dates' => $given]);

        $this->assertSame($before, file_get_contents($this->dir.'/DATES.tsv'));
        unlink($given);
    }

    public function test_m10_an_older_file_is_not_written_and_the_command_says_so(): void
    {
        copy(self::FIXTURES.'/write/README.input.md', $this->dir.'/README.md');
        $this->stampedDates($this->dir.'/DATES.tsv', '2026-10-03T10:00:00+02:00');
        $before = file_get_contents($this->dir.'/DATES.tsv');
        // 11:00+05:00 is 06:00 UTC: later on the clock face than 10:00+02:00 (08:00 UTC), earlier as an instant.
        $given = $this->stampedDates($this->dir.'.tsv', '2026-10-03T11:00:00+05:00');

        [$code, $out] = $this->run_(['--write' => true, '--board' => true, '--dates' => $given]);

        $this->assertStringContainsString('NOT updated', $out);
        $this->assertStringContainsString('older', $out);
        $this->assertStringNotContainsString('Dates updated', $out);
        $this->assertSame($before, file_get_contents($this->dir.'/DATES.tsv'));
        unlink($given);
    }

    public function test_m10_stamps_are_compared_as_instants_not_as_text(): void
    {
        copy(self::FIXTURES.'/write/README.input.md', $this->dir.'/README.md');
        // Text order says the given one is older ("T10" < "T11"); as instants 10:00 UTC is later than 11:00+05:00 (06:00 UTC).
        $this->stampedDates($this->dir.'/DATES.tsv', '2026-10-03T11:00:00+05:00');
        $given = $this->stampedDates($this->dir.'.tsv', '2026-10-03T10:00:00+00:00');

        [, $out] = $this->run_(['--write' => true, '--board' => true, '--dates' => $given]);

        $this->assertStringContainsString('Dates updated', $out);
        $this->assertSame(file_get_contents($given), file_get_contents($this->dir.'/DATES.tsv'));
        unlink($given);
    }

    public function test_m10_a_file_without_a_stamp_is_not_written_and_the_command_says_so(): void
    {
        copy(self::FIXTURES.'/write/README.input.md', $this->dir.'/README.md');
        $this->stampedDates($this->dir.'/DATES.tsv', '2026-10-01T10:00:00+02:00');
        $before = file_get_contents($this->dir.'/DATES.tsv');
        $given = $this->datesFile([['A-03', 0]]);

        [$code, $out] = $this->run_(['--write' => true, '--board' => true, '--dates' => $given]);
        unlink($given);

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('NOT updated', $out);
        $this->assertStringContainsString('# built', $out);
        $this->assertSame($before, file_get_contents($this->dir.'/DATES.tsv'));
    }

    public function test_m10_a_stamped_file_replaces_a_stampless_one(): void
    {
        copy(self::FIXTURES.'/write/README.input.md', $this->dir.'/README.md');
        file_put_contents($this->dir.'/DATES.tsv', $this->completeRows());
        $given = $this->stampedDates($this->dir.'.tsv', '2026-10-03T10:00:00+02:00');

        [, $out] = $this->run_(['--write' => true, '--board' => true, '--dates' => $given]);

        $this->assertStringContainsString('Dates updated', $out);
        $this->assertSame(file_get_contents($given), file_get_contents($this->dir.'/DATES.tsv'));
        unlink($given);
    }

    public function test_m10_dates_tsv_is_not_the_default_for_dates(): void
    {
        copy(self::FIXTURES.'/write/README.input.md', $this->dir.'/README.md');
        $this->stampedDates($this->dir.'/DATES.tsv', '2026-10-03T10:00:00+02:00');
        $before = file_get_contents($this->dir.'/README.md');

        [$code, $out] = $this->run_(['--write' => true, '--board' => true]);

        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('refused', $out);
        $this->assertSame($before, file_get_contents($this->dir.'/README.md'));
    }

    public function test_m10_pointing_dates_at_dates_tsv_itself_is_a_no_op(): void
    {
        copy(self::FIXTURES.'/write/README.input.md', $this->dir.'/README.md');
        $same = $this->stampedDates($this->dir.'/DATES.tsv', '2026-10-03T10:00:00+02:00');
        $before = file_get_contents($same);

        [$code, $out] = $this->run_(['--write' => true, '--board' => true, '--dates' => $same]);

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('already points at it', $out);
        $this->assertSame($before, file_get_contents($same));
    }

    public function test_write_is_refused_for_the_protected_directory(): void
    {
        $this->assertTrue(TaskBoardWriter::isProtected($this->dir, $this->dir.'/../'.basename($this->dir)));
        $this->assertFalse(TaskBoardWriter::isProtected($this->dir, self::FIXTURES));
        $this->assertFalse(TaskBoardWriter::isProtected($this->dir.'/missing', $this->dir));
    }

    /** A fourth card with a three-digit number, wired into the board and OVERVIEW.md. */
    private function addHundredCard(): void
    {
        $card = str_replace('A-04', 'A-100', file_get_contents($this->dir.'/A-04-fourth.md'));
        file_put_contents($this->dir.'/A-100-hundredth.md', str_replace('Fourth card', 'Hundredth card', $card));
        file_put_contents($this->dir.'/README.md', rtrim(file_get_contents($this->dir.'/README.md'))."\n| A-100 | [Hundredth card](A-100-hundredth.md) | porter | todo |\n");
        file_put_contents($this->dir.'/OVERVIEW.md', rtrim(file_get_contents($this->dir.'/OVERVIEW.md'))."\n\n### A-100 — Hundredth card · todo\nText.\n");
    }

    public function test_m12_a_three_digit_card_is_read_and_checked_like_any_other(): void
    {
        $this->addHundredCard();
        $dates = $this->datesFile([['A-100', 0]]);

        [$code, $out] = $this->run_(['--dates' => $dates]);
        unlink($dates);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('прочитано 5 карток; блокувальних розбіжностей 0; попереджень 0', $out);

        // Read means checked: break it and the rules see it (rule 3, the board row).
        $this->mutate('README.md', '| A-100 |', '| A-101 |');
        $this->assertBlocked('card A-100 has no row on the board');
    }

    public function test_m12_rule_19_names_a_three_digit_todo_card_with_code(): void
    {
        $this->addHundredCard();
        $dates = $this->datesFile([['A-100', 1, 'abc1234']]);
        [$code, $out] = $this->run_(['--dates' => $dates]);
        unlink($dates);

        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('A-100 is [todo], but main already has 1 commit(s)', $out);
        $this->assertStringContainsString('abc1234', $out);
    }

    public function test_m12_a_file_that_looks_like_a_card_but_is_not_recognised_is_named(): void
    {
        file_put_contents($this->dir.'/A-5-one-digit.md', "# A-5: odd\n");
        file_put_contents($this->dir.'/notes.md', "# Notes\n");

        [$code, $out] = $this->run_();

        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('A-5-one-digit.md:1', $out);
        $this->assertStringContainsString('notes.md:1', $out);
        $this->assertStringContainsString('блокувальних розбіжностей 2', $out);
    }

    public function test_m12_the_known_non_cards_are_not_mentioned(): void
    {
        foreach (['MILESTONES', 'REPORT', 'BACKLOG', 'DATES', 'OWNER-CHECKS'] as $name) {
            // P-378: REPORT.md is read by rule 30, so the stub carries the line it reads (the fixture holds 4 cards).
            file_put_contents($this->dir.'/'.$name.'.md', "# {$name}\n".($name === 'REPORT' ? "\nПрочитано карток: 4.\n" : ''));
        }
        file_put_contents($this->dir.'/DATES.tsv', "# built\n");
        $dates = $this->datesFile([['A-01', 0]]);

        [$code, $out] = $this->run_(['--dates' => $dates]);
        unlink($dates);

        $this->assertSame(0, $code, $out);
        foreach (['README', 'TEMPLATE', 'OVERVIEW', 'MILESTONES', 'REPORT', 'BACKLOG', 'DATES', 'OWNER-CHECKS'] as $name) {
            $this->assertStringNotContainsString($name.'.md:', $out);
            $this->assertStringNotContainsString("[{$name}.md]", $out);
        }
        $this->assertStringContainsString('прочитано 4 карток; блокувальних розбіжностей 0; попереджень 0', $out);
    }

    // ---- P-213: rule 26 and the owner-checks list ----

    private function ownerSection(string $where, string $what = "**Що:** чи видно кнопку?\n"): string
    {
        return "## Перевірка власником\n\n{$where}\n\n{$what}";
    }

    public function test_rule_26_a_review_card_with_where_passes_both_21_and_26(): void
    {
        $this->makeFourthReview(withOwnerCheck: true, section: $this->ownerSection('**Де:** `/admin/x`.'));

        $out = $this->assertNotBlocked('[26] Картка review без рядка «Де» у розділі «Перевірка власником» (блокувальне): 0');
        $this->assertStringContainsString('[21] Картка review без непорожнього розділу «Перевірка власником» (блокувальне): 0', $out);
    }

    public function test_rule_26_a_non_empty_section_without_where_passes_21_and_fails_only_26(): void
    {
        $this->makeFourthReview(withOwnerCheck: true, section: "## Перевірка власником\n\n**Що:** чи видно кнопку?\n");

        $out = $this->assertBlocked('A-04 is [review] and its [## Перевірка власником] section has no [Де:] line');
        $this->assertStringContainsString('[21] Картка review без непорожнього розділу «Перевірка власником» (блокувальне): 0', $out);
        $this->assertStringContainsString('[26] Картка review без рядка «Де» у розділі «Перевірка власником» (блокувальне): 1', $out);
        $this->assertStringContainsString('A-04-fourth.md:', $out);
    }

    public function test_rule_26_does_not_repeat_rule_21_on_a_missing_section(): void
    {
        $this->makeFourthReview(withOwnerCheck: false);

        $out = $this->assertBlocked('A-04 is [review] and has no [## Перевірка власником] section');
        $this->assertStringContainsString('[26] Картка review без рядка «Де» у розділі «Перевірка власником» (блокувальне): 0', $out);
    }

    public function test_rule_26_an_empty_where_line_is_no_where(): void
    {
        $this->makeFourthReview(withOwnerCheck: true, section: $this->ownerSection('**Де:**'));

        $this->assertBlocked('has no [Де:] line with text');
    }

    public function test_rule_26_reads_the_same_field_as_21_so_a_where_in_another_section_does_not_count(): void
    {
        $this->makeFourthReview(withOwnerCheck: true, section: "## Перевірка власником\n\n**Що:** чи видно?\n\n## Перевірка власником приймання, 2026-10-11\n\n**Де:** `/admin/x`\n");

        $this->assertBlocked('has no [Де:] line with text');
    }

    public function test_rule_26_ignores_a_card_that_is_not_in_review(): void
    {
        $this->assertNotBlocked('[26] Картка review без рядка «Де» у розділі «Перевірка власником» (блокувальне): 0');
    }

    /** @return array<string, array{0: string, 1: list<string>}> */
    public static function whereKeys(): array
    {
        return [
            'an address' => ['**Де:** меню «Парк одиниць», `/admin/fleet-units`.', ['/admin/fleet-units']],
            'list, item and create are one screen' => ['**Де:** `/admin/orders`, `/admin/orders/<id>`, `/admin/orders/1711`, `/admin/orders/create`.', ['/admin/orders']],
            'two screens, two keys' => ['**Де:** «Позначки дошки» (`/admin/board-marks`) і `/admin/occupancy-board`.', ['/admin/board-marks', '/admin/occupancy-board']],
            'a screen name after "екран"' => ['**Де:** екран «Видача й повернення», кнопка «Скасувати бронь».', ['«Видача й повернення»']],
            'a screen name after "список"' => ['**Де:** список «Видача й повернення», сам рядок.', ['«Видача й повернення»']],
            'a bold menu item' => ['**Де:** і новий пункт меню **«Застави»** — список.', ['«Застави»']],
            'a button in guillemets is not a screen' => ['**Де:** картка замовлення, кнопка «Узяти заставу».', ['Інше']],
            'nothing to look at' => ['**Де:** дивитися нічого — це сторожі.', ['Дивитися нічого']],
            'nothing wins over an address in the explanation' => ['**Де:** дивитися нічого, бачив `/admin/orders`.', ['Дивитися нічого']],
            'no place' => ['**Де:** будь-яка сторінка адмінки.', ['Інше']],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('whereKeys')]
    public function test_owner_list_group_keys_come_from_the_where_text(string $where, array $expected): void
    {
        $this->assertSame($expected, \App\Support\Docs\OwnerCheckList::keys($where));
    }

    public function test_owner_list_takes_where_and_what_verbatim_and_stops_where_at_the_next_label(): void
    {
        $section = "**Де:** меню «А»,\nдругий рядок `/admin/a`.\n\n**Що:**\n\n- пункт один\n- пункт **два**\n\n**Чого не доведено:** х\n";

        $this->assertSame("**Де:** меню «А»,\nдругий рядок `/admin/a`.", \App\Support\Docs\OwnerCheckList::where($section));
        $this->assertSame("**Що:**\n\n- пункт один\n- пункт **два**\n\n**Чого не доведено:** х", \App\Support\Docs\OwnerCheckList::what($section));
    }

    public function test_owner_list_is_written_with_write_groups_by_place_and_is_identical_on_a_second_run(): void
    {
        $this->makeFourthReview(withOwnerCheck: true, section: $this->ownerSection('**Де:** меню «Замовлення», `/admin/orders/<id>`.', "**Що:** чи видно кнопку?\n"));

        [$code, $out] = $this->run_(['--write' => true]);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Owner checks regenerated', $out);
        $first = file_get_contents($this->dir.'/OWNER-CHECKS.md');

        $this->assertStringContainsString('Карток у `review`: 1. Груп: 1', $first);
        $this->assertStringContainsString("## /admin/orders (1)\n\n### [A-04](A-04-fourth.md) — Fourth card\n\n**Де:** меню «Замовлення», `/admin/orders/<id>`.\n\n**Що:** чи видно кнопку?", $first);

        [, $second] = $this->run_(['--write' => true]);
        $this->assertSame($first, file_get_contents($this->dir.'/OWNER-CHECKS.md'));
        $this->assertStringNotContainsString('OWNER-CHECKS.md]', $second, 'the generated file is not mistaken for a card');
    }

    public function test_owner_list_is_not_written_when_write_board_is_refused(): void
    {
        copy(self::FIXTURES.'/write/README.input.md', $this->dir.'/README.md');

        [$code] = $this->run_(['--write' => true, '--board' => true]);

        $this->assertSame(1, $code);
        $this->assertFileDoesNotExist($this->dir.'/OWNER-CHECKS.md');
    }

    public function test_owner_list_does_not_list_the_acceptance_section_or_cards_outside_review(): void
    {
        $this->makeFourthReview(withOwnerCheck: true, section: "## Перевірка власником\n\n**Де:** `/admin/x`\n\n**Що:** так?\n\n## Перевірка власником приймання, 2026-10-11\n\nприйнято, слово-маркер-приймання\n");

        $this->run_(['--write' => true]);
        $text = file_get_contents($this->dir.'/OWNER-CHECKS.md');

        $this->assertStringNotContainsString('слово-маркер-приймання', $text);
        $this->assertStringNotContainsString('A-01', $text);
    }
}
