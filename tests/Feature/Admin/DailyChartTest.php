<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use App\Support\Docs\DailyNumbers;
use App\Support\Docs\DailyReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * P-586: the dynamics chart of the Розробка screen - closed cards, written cards and commits with code, by day.
 *
 * The one rule that governs it: the chart and the text under it must be the SAME numbers. They are, because both
 * come from the committed `docs/daily/*.md` and nothing is recomputed from git (ADR 0030 §1). The reader of those
 * files ({@see DailyNumbers}) depends on the wording of the writer ({@see DailyReport::skeleton()}), and that is a
 * silent dependency - so the first test here writes a report with the writer and reads it back with the reader.
 * The day the two drift apart, this goes red instead of the chart quietly emptying itself.
 */
class DailyChartTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/daily-chart-'.bin2hex(random_bytes(6));
        mkdir($this->dir);
        config(['development.daily_dir' => $this->dir]);
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->dir));
        parent::tearDown();
    }

    /** @param list<string> $written @param list<string> $closed */
    private function skeleton(string $date, int $commits, int $code, int $docs, array $written, array $closed): string
    {
        return DailyReport::skeleton([
            'date' => $date,
            'commits' => $commits, 'code' => $code, 'docs' => $docs,
            'cards_written' => $written, 'cards_closed' => $closed,
            'runs' => ['state' => 'known', 'count' => 147, 'median' => 34, 'failed' => 48, 'since' => '2026-10-12'],
            'backup' => ['state' => 'past'],
            'working_server' => ['state' => 'past'],
        ]);
    }

    private function report(string $date, string $text): void
    {
        file_put_contents($this->dir.'/'.$date.'.md', $text);
    }

    private function screen(): string
    {
        return $this->actingAs(User::factory()->fullAccess()->create())->get('/admin/development')->assertOk()->getContent();
    }

    public function test_what_the_writer_prints_is_what_the_reader_reads_back(): void
    {
        $text = $this->skeleton('2026-10-18', 193, 39, 154, array_fill(0, 37, 'P-1'), array_fill(0, 39, 'P-2'));

        $this->assertSame(
            ['commits' => 193, 'code' => 39, 'docs' => 154, 'written' => 37, 'closed' => 39],
            DailyNumbers::of($text),
            'the chart reads the report the daily instrument writes - if the wording moves, this is where it is seen',
        );
    }

    /**
     * A dash is the writer's way of saying «the list was empty», which is a measured zero. Reading it as «unknown»
     * would break the line where the truth is a floor - the mirror of the lie P-587 took out of the runs row.
     */
    public function test_an_empty_list_is_a_zero_and_a_missing_line_is_a_gap(): void
    {
        $empty = $this->skeleton('2026-10-19', 4, 0, 4, [], []);
        $this->assertSame(['commits' => 4, 'code' => 0, 'docs' => 4, 'written' => 0, 'closed' => 0], DailyNumbers::of($empty));

        $silent = DailyNumbers::of("# 20 жовтня 2026\n\nніяких чисел тут немає\n");
        $this->assertSame(['commits' => null, 'code' => null, 'docs' => null, 'written' => null, 'closed' => null], $silent);
    }

    public function test_the_screen_draws_the_series_and_the_same_numbers_stand_in_its_table(): void
    {
        $this->report('2026-10-17', $this->skeleton('2026-10-17', 10, 3, 7, array_fill(0, 2, 'P-1'), array_fill(0, 5, 'P-2')));
        $this->report('2026-10-18', $this->skeleton('2026-10-18', 193, 39, 154, array_fill(0, 37, 'P-1'), array_fill(0, 39, 'P-2')));

        $html = $this->screen();

        $this->assertStringContainsString('data-daily-chart', $html, 'the chart is on the screen');
        $this->assertSame(3, preg_match_all('~<polyline class="dev-chart-line~', $html), 'three series, one axis');
        $this->assertSame(3, preg_match_all('~<li><span class="dev-chart-key~', $html), 'and a legend that names them');

        // The numbers of the table are the numbers of the reports - the claim the card makes about the whole screen.
        preg_match('~<tr data-chart-day="2026-10-18">(.*?)</tr>~s', $html, $row);
        preg_match_all('~<td class="dev-num">(\d*)</td>~', $row[1] ?? '', $cells);
        $this->assertSame(['39', '37', '39', '193'], $cells[1], 'closed, written, commits with code, commits in all');

        // And the text of that same day, which the accordion prints below, says the same thing.
        $this->assertMatchesRegularExpression('~коміти\s+193~u', $html);
    }

    /** The peak the screen names is the peak in the data, and it is read, not guessed (P-586). */
    public function test_the_sentence_above_the_chart_names_the_real_peak(): void
    {
        $this->report('2026-10-17', $this->skeleton('2026-10-17', 10, 3, 7, [], array_fill(0, 5, 'P-2')));
        $this->report('2026-10-14', $this->skeleton('2026-10-14', 20, 6, 14, [], array_fill(0, 52, 'P-2')));

        $html = $this->screen();

        // The sentence is wrapped in the view, so the words are matched across the line breaks it carries.
        $this->assertMatchesRegularExpression('~Пік закритих — 52\s+\(14 жовтня 2026\)~u', $html);
        $this->assertMatchesRegularExpression('~пік комітів з кодом — 6\s+\(14 жовтня 2026\)~u', $html);
    }

    /** One day is not a trend: the screen draws nothing rather than a line through a single point. */
    public function test_a_single_day_draws_no_chart(): void
    {
        $this->report('2026-10-17', $this->skeleton('2026-10-17', 10, 3, 7, [], []));

        $this->assertStringNotContainsString('data-daily-chart', $this->screen());
    }

    /** Nothing in the display asks git: the numbers were frozen the day they were measured (ADR 0030 §1). */
    public function test_the_chart_reads_files_and_never_git(): void
    {
        $reader = (string) file_get_contents(base_path('app/Support/Docs/DailyNumbers.php'));

        foreach (['git ', 'exec(', 'shell_exec', 'proc_open', 'Process'] as $needle) {
            $this->assertStringNotContainsString($needle, $reader, 'the chart\'s numbers come from the committed reports, not from a command');
        }
    }
}
