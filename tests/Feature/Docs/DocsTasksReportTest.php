<?php

namespace Tests\Feature\Docs;

use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * docs/tasks/M-03-tasks-report.md. The fixture in tests/Fixtures/Docs/report
 * has known numbers: two milestones, all six kinds, one cancelled card (a
 * cancelled "доведення" that also points at A-02), A-02 with two counted
 * returns, and A-09 open longer than the others. Nothing here touches docs/tasks.
 */
class DocsTasksReportTest extends TestCase
{
    private const DIR = __DIR__.'/../../Fixtures/Docs/report';

    private const TODAY = '2026-10-07';

    /** @return array{0: int, 1: string} */
    private function report(array $options = []): array
    {
        $code = Artisan::call('docs:tasks:report', ['--path' => self::DIR, '--today' => self::TODAY] + $options);

        return [$code, Artisan::output()];
    }

    public function test_the_whole_report_matches_the_expected_file_byte_for_byte(): void
    {
        [$code, $out] = $this->report(['--dates' => self::DIR.'/dates.tsv']);

        $this->assertSame(0, $code);
        $this->assertSame(file_get_contents(self::DIR.'/../report-expected.md'), $out);
        foreach (['## 1. Віхи', '## 2. Види', '## 3. Куди повертаємось', '## 4. Час', '## 5. Чекає на людину', '## 6. Проблеми'] as $heading) {
            $this->assertStringContainsString($heading, $out);
        }
    }

    public function test_the_return_share_is_computed_by_the_printed_formula_cancelled_and_process_stay_out(): void
    {
        [, $out] = $this->report();

        // 10 cards: 1 процес, 1 cancelled non-process (a "доведення" too), 2 counted returns (A-03, A-04).
        // Denominator 10 - 1 - 1 = 8; if the cancelled one leaked into the numerator it would be 3 / 8 = 37.5%,
        // if the cancelled card stayed in the denominator it would be 2 / 9 = 22.2%, if процес did, 2 / 9 as well.
        $this->assertStringContainsString('- чисельник: 2 ', $out);
        $this->assertStringContainsString('- знаменник: 8 = 10 усього − 1 процес − 1 скасованих не-процес', $out);
        $this->assertStringContainsString('- частка: 2 / 8 = 25.0%', $out);
        $this->assertStringNotContainsString('37.5%', $out);
        $this->assertStringNotContainsString('22.2%', $out);
    }

    public function test_a_cancelled_return_is_not_counted_in_where_we_return_to(): void
    {
        [, $out] = $this->report();

        // A-07 (cancelled) also names A-02, so A-02 has three dependents but two counted returns.
        $this->assertStringContainsString('| A-02 Built feature | 2 | A-03, A-04 |', $out);
        $this->assertStringNotContainsString('A-07', explode('## 4.', explode('## 3.', $out)[1])[0]);
    }

    public function test_without_dates_the_time_section_is_present_and_marked_skipped_with_a_reason(): void
    {
        [$code, $out] = $this->report();

        $this->assertSame(0, $code);
        $this->assertStringContainsString('## 4. Час', $out);
        $this->assertStringContainsString('**Розділ пропущено:** файл дат не передано', $out);
        $this->assertStringContainsString('## 5. Чекає на людину', $out);
        $this->assertStringNotContainsString('Медіана', $out);
    }

    public function test_an_unreadable_dates_file_skips_the_section_with_the_reason_and_does_not_fail(): void
    {
        [$code, $out] = $this->report(['--dates' => self::DIR.'/no-such-file.tsv']);

        $this->assertSame(0, $code);
        $this->assertStringContainsString('**Розділ пропущено:** файл дат [', $out);
        $this->assertStringContainsString('не читається', $out);
    }

    public function test_the_median_counts_only_closed_cards(): void
    {
        // Only A-01 (0 days) and A-02 (3 days) have a close date; every other close date is empty.
        $tsv = tempnam(sys_get_temp_dir(), 'dates');
        file_put_contents($tsv, implode("\n", [
            "A-01\t2026-09-21\t2026-09-21\t2",
            "A-02\t2026-09-21\t2026-09-24\t3",
            "A-03\t2026-09-22\t\t2",
            "A-04\t2026-09-22\t\t3",
            "A-05\t2026-09-23\t\t2",
            "A-06\t2026-09-24\t\t1",
            "A-07\t2026-09-24\t\t2",
            "A-08\t2026-09-25\t\t2",
            "A-09\t2026-09-21\t\t1",
            "A-10\t2026-09-28\t\t1",
        ])."\n");

        try {
            [$code, $out] = $this->report(['--dates' => $tsv]);
        } finally {
            unlink($tsv);
        }

        $this->assertSame(0, $code);
        // (0 + 3) / 2 = 1.5; if the open cards' empty dates counted as zero it would be 0.
        $this->assertStringContainsString('- медіана: 1.5 дн. по 2 закритих; значення: 0, 3', $out);
        $this->assertStringContainsString('Карток `done` без дати закриття в файлі: 3 (A-03, A-04, A-05)', $out);
    }

    public function test_out_writes_the_report_to_a_file_and_prints_only_a_confirmation(): void
    {
        $file = sys_get_temp_dir().'/report-'.bin2hex(random_bytes(4)).'.md';

        try {
            [$code, $out] = $this->report(['--dates' => self::DIR.'/dates.tsv', '--out' => $file]);

            $this->assertSame(0, $code);
            $this->assertStringContainsString('Report written', $out);
            $this->assertStringNotContainsString('## 1.', $out);
            $this->assertSame(file_get_contents(self::DIR.'/../report-expected.md'), file_get_contents($file));
        } finally {
            @unlink($file);
        }
    }
}
