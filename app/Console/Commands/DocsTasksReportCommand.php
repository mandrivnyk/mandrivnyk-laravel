<?php

namespace App\Console\Commands;

use App\Support\Docs\TaskChecker;
use App\Support\Docs\TaskCorpus;
use App\Support\Docs\TaskDates;
use App\Support\Docs\TaskReport;
use DateTimeImmutable;
use Illuminate\Console\Command;
use RuntimeException;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * docs/tasks/M-03-tasks-report.md: where the project stands, in Markdown, on
 * stdout (or into --out). Reads files only: no database, no git. Dates come
 * from a TSV built on the host by tools/task-dates.sh. The executor never
 * writes docs/tasks/REPORT.md; the review session does, from this output.
 */
class DocsTasksReportCommand extends Command
{
    protected $signature = 'docs:tasks:report
        {--path= : Directory with the cards (defaults to docs/tasks; used by the tests)}
        {--dates= : TSV from tools/task-dates.sh; without it the time section is printed as skipped}
        {--today= : Date (YYYY-MM-DD) that "now" means in the time section; defaults to today}
        {--out= : Write the report into this file instead of stdout}';

    protected $description = 'Report the state of the task cards in docs/tasks: milestones, kinds, returns, time, waiting, problems';

    public function handle(): int
    {
        $path = $this->option('path');
        $dir = $path !== null && $path !== '' ? (string) $path : base_path('docs/tasks');
        if (! is_dir($dir)) {
            $this->error("Directory [{$dir}] does not exist.");

            return self::FAILURE;
        }

        $todayOption = $this->option('today');
        $today = $todayOption !== null && $todayOption !== ''
            ? DateTimeImmutable::createFromFormat('!Y-m-d', (string) $todayOption)
            : new DateTimeImmutable('today');
        if ($today === false) {
            $this->error('--today must be a date as YYYY-MM-DD.');

            return self::FAILURE;
        }

        $dates = null;
        $reason = null;
        $datesOption = $this->option('dates');
        if ($datesOption === null || $datesOption === '') {
            $reason = 'файл дат не передано (--dates=<шлях>; збирається на хості: tools/task-dates.sh)';
        } else {
            try {
                $dates = TaskDates::fromFile((string) $datesOption);
            } catch (RuntimeException $e) {
                $reason = $e->getMessage();
            }
        }

        $corpus = TaskCorpus::load($dir);
        $checker = new TaskChecker(retroDates: $dates);
        $findings = $checker->check($corpus);
        $text = (new TaskReport)->render($corpus, $findings, $dates, $reason, $today, $checker->retroBeforeRule);

        $out = $this->option('out');
        if ($out !== null && $out !== '') {
            if (file_put_contents((string) $out, $text) === false) {
                $this->error("Cannot write [{$out}].");

                return self::FAILURE;
            }
            $this->line("Report written: {$out}");

            return self::SUCCESS;
        }

        // Raw: Markdown holds "<...>", which the console formatter would swallow as a style tag.
        $this->output->write($text, false, OutputInterface::OUTPUT_RAW);

        return self::SUCCESS;
    }
}
