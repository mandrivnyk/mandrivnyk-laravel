<?php

namespace Tests\Feature\Docs;

use App\Support\Docs\BacklogRemainder;
use App\Support\Docs\Finding;
use App\Support\Docs\TaskChecker;
use App\Support\Docs\TaskCorpus;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * docs/tasks/P-371. BACKLOG.md stands in NOT_CARDS, so every check passed it by, and its own rule
 * (a row goes when it becomes a card) had no guard: on 2026-10-19, 18 of its 33 rows described work
 * that was done. Rule 29 fails when a row names a card as its blocker and that card is done or
 * cancelled; the report prints the rows apart from the open cards.
 *
 * The fixture cards: A-01 done, A-02 done (with a note), A-03 todo, A-04 todo.
 */
class RemainderWaitsForOpenCardTest extends TestCase
{
    private const VALID = __DIR__.'/../../Fixtures/Docs/valid';

    private const REPORT = __DIR__.'/../../Fixtures/Docs/report';

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = sys_get_temp_dir().'/docs-remainder-'.bin2hex(random_bytes(6));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir.'/*') as $file) {
            unlink($file);
        }
        rmdir($this->dir);

        parent::tearDown();
    }

    private function copy(string $from): void
    {
        foreach (glob($from.'/*') as $file) {
            copy($file, $this->dir.'/'.basename($file));
        }
    }

    private function backlog(string $body): void
    {
        file_put_contents($this->dir.'/BACKLOG.md', $body);
    }

    private const LEGEND = <<<'MD'
# Залишок

| Блокувальник | Що означає |
|---|---|
| `після X` | технічно залежить від картки `X` |

MD;

    /** @return array{0: int, 1: string} */
    private function check(): array
    {
        $code = Artisan::call('docs:tasks:check', ['--path' => $this->dir]);

        return [$code, Artisan::output()];
    }

    public function test_a_row_that_waits_for_a_done_card_is_blocking_and_names_the_file_and_the_line(): void
    {
        $this->copy(self::VALID);
        $this->backlog(self::LEGEND."\n## розділ\n\n| Пункт | Блокувальник | Суть |\n|---|---|---|\n| Чекає на здану | `після A-01` | текст |\n");

        [$code, $out] = $this->check();

        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('[29]', $out);
        $this->assertStringContainsString('BACKLOG.md:11', $out);
        $this->assertStringContainsString('waits for [A-01], which is done', $out);
        $this->assertStringContainsString('блокувальних розбіжностей 1', $out);
    }

    public function test_the_card_form_with_several_cards_and_a_done_card_with_a_note_are_caught_too(): void
    {
        $this->copy(self::VALID);
        $this->backlog(self::LEGEND."\n| Пункт | Блокувальник | Суть |\n|---|---|---|\n| Екрани | `картки A-02, A-03` | текст |\n");

        [$code, $out] = $this->check();

        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('waits for [A-02], which is done', $out);
        $this->assertStringNotContainsString('waits for [A-03]', $out, 'A-03 is todo: the row is right to wait for it');
        $this->assertStringContainsString('блокувальних розбіжностей 1', $out);
    }

    public function test_the_stage_table_with_the_blocker_in_the_third_column_is_read_too(): void
    {
        $this->copy(self::VALID);
        $this->backlog(self::LEGEND."\n| Етап | Пункти | Блокувальник | Що |\n|---|---|---|---|\n| C | 9, 10 | `після A-01` | сторінки |\n");

        [$code, $out] = $this->check();

        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('waits for [A-01], which is done', $out);
    }

    public function test_the_permitting_direction_a_row_waiting_for_an_unfinished_card_passes(): void
    {
        $this->copy(self::VALID);
        $this->backlog(self::LEGEND."\n| Пункт | Блокувальник | Суть |\n|---|---|---|\n| Чекає на живу | `після A-03` | текст |\n| Чекає на живу | `після A-04` | текст |\n| Подія | `після решти` | без картки |\n| Рішення | `рішення` | `A-01` названа лише в описі |\n");

        [$code, $out] = $this->check();

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('[29] Рядок залишку (BACKLOG.md) чекає на картку, яка вже done або скасована (блокувальне): 0', $out);
    }

    public function test_the_legend_table_and_the_description_column_are_not_blockers(): void
    {
        $this->copy(self::VALID);
        // A-01 is done and is named in the legend (first column) and in a description: neither is a blocker.
        $this->backlog("| Блокувальник | Що означає |\n|---|---|\n| `після A-01` | приклад у довіднику |\n\n| Пункт | Блокувальник | Суть |\n|---|---|---|\n| Рядок | `можна зараз` | зробила A-01 |\n");

        [$code, $out] = $this->check();

        $this->assertSame(0, $code, $out);
    }

    public function test_a_directory_without_a_backlog_is_not_a_failure(): void
    {
        $this->copy(self::VALID);

        [$code, $out] = $this->check();

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('[29]', $out);
    }

    public function test_the_parser_counts_the_work_rows_by_section_and_skips_the_legend(): void
    {
        $remainder = BacklogRemainder::parse(self::LEGEND."\n## каталог\n\n| Пункт | Блокувальник | Суть |\n|---|---|---|\n| a | `схема` | x |\n| b | `після P-31` | y |\n\n## магазин\n\n| Етап | Пункти | Блокувальник | Що |\n|---|---|---|---|\n| c | 1 | `рішення` | z |\n");

        $this->assertSame(3, $remainder->count());
        $this->assertSame(['каталог' => 2, 'магазин' => 1], $remainder->bySection());
        $this->assertSame([], $remainder->rows[0]['cards']);
        $this->assertSame(['P-31'], $remainder->rows[1]['cards']);
    }

    public function test_the_real_remainder_waits_for_no_finished_card(): void
    {
        $findings = (new TaskChecker(null, null))->check(TaskCorpus::load(base_path('docs/tasks')));

        $this->assertSame([], array_map(fn (Finding $f) => $f->location().' '.$f->message, array_values(array_filter($findings, fn (Finding $f) => $f->rule === '29'))));
        $this->assertGreaterThan(0, BacklogRemainder::load(base_path('docs/tasks'))->count(), 'the rule reads rows: a file it could not read would pass');
    }

    public function test_the_report_prints_open_cards_and_remainder_rows_as_two_numbers_with_formulas(): void
    {
        $this->copy(self::REPORT);
        $this->backlog(self::LEGEND."\n## прокат\n\n| Пункт | Блокувальник | Суть |\n|---|---|---|\n| a | `схема` | x |\n| b | `рішення` | y |\n\n## магазин\n\n| Пункт | Блокувальник | Суть |\n|---|---|---|\n| c | `можна зараз` | z |\n");

        Artisan::call('docs:tasks:report', ['--path' => $this->dir, '--today' => '2026-10-07']);
        $out = Artisan::output();

        // The fixture: 10 cards, 5 done, 1 cancelled, so 4 open (the milestone table agrees).
        $this->assertStringContainsString('- відкритих карток: 4 = 10 усього − 5 done − 1 скасовано', $out);
        $this->assertStringContainsString('- пунктів залишку: 3 = рядків таблиць у BACKLOG.md', $out);
        $this->assertStringContainsString('за розділами: прокат 2, магазин 1', $out);
        $this->assertStringContainsString('Жодне з двох чисел саме по собі не відповідає на «скільки лишилося»', $out);
    }

    public function test_without_a_backlog_the_report_is_what_it_was(): void
    {
        $this->copy(self::REPORT);

        Artisan::call('docs:tasks:report', ['--path' => $this->dir, '--today' => '2026-10-07', '--dates' => $this->dir.'/dates.tsv']);

        $this->assertSame(file_get_contents(self::REPORT.'/../report-expected.md'), Artisan::output());
    }
}
