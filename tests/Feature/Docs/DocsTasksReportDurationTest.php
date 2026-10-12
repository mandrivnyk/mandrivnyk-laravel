<?php

namespace Tests\Feature\Docs;

use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * P-246. The duration subsection of report section 4 reads the seventh column of the dates
 * file and nothing else. The fixture cards are those of tests/Fixtures/Docs/report: A-03 is a
 * `доведення` and A-02 a `функція`, both done.
 */
class DocsTasksReportDurationTest extends TestCase
{
    private const DIR = __DIR__.'/../../Fixtures/Docs/report';

    /** A-03: five runs of 10 minutes and one of 40 (an outlier); A-02: one run, unsigned. */
    private function rows(string $a03Last = '40m'): string
    {
        $runs = ['1111111|10m|porter (sonnet)', '2222222|10m|porter (sonnet)', '3333333|10m|porter (sonnet)',
            '4444444|10m|porter (sonnet)', '5555555|10m|etl-builder (sonnet)', '6666666|'.$a03Last.'|porter (sonnet)'];

        return implode("\n", [
            "A-01\t2026-09-21\t2026-09-21\t2\t0\t",
            "A-02\t2026-09-21\t2026-09-23\t3\t1\taaaaaaa\taaaaaaa|",
            "A-03\t2026-09-22\t2026-09-22\t2\t6\t1111111,2222222,3333333,4444444,5555555,6666666\t".implode(';', $runs),
            "A-04\t2026-09-22\t2026-09-24\t3\t0\t",
            "A-05\t2026-09-23\t2026-10-06\t2\t0\t",
            "A-06\t2026-09-24\t\t1\t0\t",
        ])."\n";
    }

    private function report(string $tsv): string
    {
        $file = tempnam(sys_get_temp_dir(), 'dates');
        file_put_contents($file, $tsv);
        try {
            $code = Artisan::call('docs:tasks:report', ['--path' => self::DIR, '--today' => '2026-10-07', '--dates' => $file]);
            $this->assertSame(0, $code);

            return Artisan::output();
        } finally {
            unlink($file);
        }
    }

    private function subsection(string $out): string
    {
        $this->assertStringContainsString('### Тривалість прогонів', $out);

        return substr($out, strpos($out, '### Тривалість прогонів'), strpos($out, '## 5.') - strpos($out, '### Тривалість прогонів'));
    }

    public function test_coverage_is_named_and_the_median_says_what_it_leaves_out(): void
    {
        $sub = $this->subsection($this->report($this->rows()));

        $this->assertStringContainsString('- закритих карток з рядком у файлі дат: 5', $sub);
        $this->assertStringContainsString('- з тривалістю хоча б в одному прогоні: 1', $sub);
        $this->assertStringContainsString('- з код-комітами, але жоден не має розбірної тривалості: 1', $sub);
        $this->assertStringContainsString('- без код-комітів у файлі: 3', $sub);
        $this->assertStringContainsString('- медіана за всіма: 10 хв по 6 прогонах із 1 карток; 4 з 5 закритих карток у цю медіану не входять', $sub);
    }

    public function test_slices_by_agent_and_kind_and_the_outlier_come_from_the_file(): void
    {
        $sub = $this->subsection($this->report($this->rows()));

        $this->assertStringContainsString('| porter | 5 | 10 хв | 40 хв |', $sub);
        $this->assertStringContainsString('Замало даних для медіани (менше 5 прогонів): etl-builder (1).', $sub);
        $this->assertStringContainsString('| доведення | 6 | 10 хв | 40 хв |', $sub);
        $this->assertStringContainsString('| A-03 | 6666666 | 40 хв | 10 хв | 4.0 |', $sub);
        $this->assertStringContainsString('Викидів: 1.', $sub);
        $this->assertStringContainsString('довше за 3 медіани свого виду картки', $sub);
    }

    public function test_changing_the_file_changes_the_report_by_exactly_the_coverage_it_touched(): void
    {
        $base = $this->subsection($this->report($this->rows()));
        // The last run's duration is garbled: the card keeps five good runs, the report does not fall.
        $garbled = $this->subsection($this->report($this->rows('невідомо')));

        $this->assertStringContainsString('код-комітів закритих карток: 7; з розбірною тривалістю: 6; без трейлера: 1; з нерозбірним значенням: 0', $base);
        $this->assertStringContainsString('з розбірною тривалістю: 5; без трейлера: 1; з нерозбірним значенням: 1', $garbled);
        $this->assertStringContainsString('Викидів: 1.', $base);
        $this->assertStringNotContainsString('Викидів: 1.', $garbled);
        $this->assertStringContainsString('- викидів немає (0)', $garbled);
    }

    public function test_age_and_duration_are_two_figures_with_two_captions_and_never_one(): void
    {
        $out = $this->report($this->rows());
        $sub = $this->subsection($out);
        $age = substr($out, strpos($out, '## 4. Час'), strpos($out, '### Тривалість прогонів') - strpos($out, '## 4. Час'));

        // Duration: declared as the executor's own words, age: as a fact from git.
        $this->assertStringContainsString('Це слова виконавця про себе, не вимір.', $sub);
        $this->assertStringContainsString('Вік картки вище — факт із git.', $sub);
        $this->assertStringContainsString('не зведено в одне число', $sub);
        // Every duration figure of the subsection carries the self-report label, and no day appears in it.
        $this->assertStringNotContainsString(' дн.', $sub);
        $this->assertStringContainsString('(самозвіт)', $sub);
        // The age part stays as it was: days, from git dates, and no durations in it.
        $this->assertStringContainsString('Медіана днів від появи до done', $age);
        $this->assertDoesNotMatchRegularExpression('/\d\s*(хв|год)/u', $age);
        // No overall percentage anywhere (ADR 0030, P-81).
        $this->assertDoesNotMatchRegularExpression('/\d\s*%/', $sub);
    }

    public function test_the_older_file_without_the_trailer_column_prints_no_subsection(): void
    {
        $out = $this->report(file_get_contents(self::DIR.'/dates.tsv'));

        $this->assertStringNotContainsString('### Тривалість прогонів', $out);
    }

    public function test_the_report_code_never_calls_git(): void
    {
        $src = file_get_contents(base_path('app/Support/Docs/TaskDurationReport.php'));

        $this->assertDoesNotMatchRegularExpression('/\b(exec|shell_exec|passthru|proc_open|popen|system)\s*\(|Process::/', $src);
    }
}
