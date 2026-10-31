<?php

namespace App\Console\Commands;

use App\Support\Docs\DailyReport;
use App\Support\Leftovers\WorkingServerTestDatabases;
use Illuminate\Console\Command;

/**
 * P-510: the daily report's instrument. `--date=` prints one day's measured skeleton; `--backfill`
 * writes a file for every day that has commits and no report yet, and never touches one that exists.
 *
 * It prints NUMBERS. The reasoning - what was disproved, where the time went - is written by a person
 * who read the day; a generated «what worries us» would devalue every report at once (the card's words).
 *
 * The run journal lives outside the container (`~/.local/state/mandrivnyk/test-runs.log`), so it is
 * read from an export inside the project ({@see DailyReport::RUNS}, git-ignored). Without that export
 * the report says the instrument cannot see the journal - which is a different sentence from «there
 * were no runs» and from «the journal did not exist yet».
 */
class DocsDayCommand extends Command
{
    protected $signature = 'docs:day
        {--date= : the day, Y-m-d; today by default}
        {--backfill : write a file for every day with commits that has none}
        {--index : (re)write docs/daily/README.md}
        {--runs= : the exported run journal; storage/app/test-runs.tsv by default}
        {--backup= : the state of the backup disk as tools/backup-state.sh recorded it; storage/app/backup-state.tsv by default}
        {--root= : the repository to read; the running application by default (P-529: a test must be able to point elsewhere)}
        {--out= : where the reports live; docs/daily by default, relative to --root unless it starts with /}';

    protected $description = 'Денний звіт: зміряний скелет за день, відновлення минулих днів і покажчик';

    public function handle(): int
    {
        // P-529: --root exists because without it this command ALWAYS wrote into the application's own
        // docs/daily - including from a test, which is how `docs/daily/2026-10-28.md` turned up in the
        // working tree in the middle of a gate run and made `tools/verify.sh` red on a tree that moved.
        $root = rtrim((string) ($this->option('root') ?: base_path()), '/');
        $runs = $this->option('runs') ?: null;
        $backup = $this->option('backup') ?: null;
        $out = (string) ($this->option('out') ?: DailyReport::DIRECTORY);
        $directory = str_starts_with($out, '/') ? $out : $root.'/'.$out;

        if ($this->option('backfill')) {
            $this->backfill($root, $directory, $runs, $backup);
        }
        if ($this->option('index')) {
            $this->index($directory);
        }
        if ($this->option('backfill') || $this->option('index')) {
            return self::SUCCESS;
        }

        $date = (string) ($this->option('date') ?: now()->toDateString());
        if (! preg_match('~^\d{4}-\d{2}-\d{2}$~', $date)) {
            $this->error('Дата має бути у вигляді Y-m-d: '.$date);

            return self::FAILURE;
        }
        $this->line(DailyReport::skeleton(DailyReport::of($date, $root, $runs, null, $backup, fn (): ?int => app(WorkingServerTestDatabases::class)->count())));

        return self::SUCCESS;
    }

    private function backfill(string $root, string $directory, ?string $runs, ?string $backup): void
    {
        if (! is_dir($directory)) {
            mkdir($directory, 0o775, true);
        }
        $written = 0;
        $kept = 0;
        $empty = 0;
        foreach (DailyReport::daysWithCommits($root) as $date) {
            $path = $directory.'/'.$date.'.md';
            if (is_file($path)) {
                $kept++;

                continue;
            }
            $data = DailyReport::of($date, $root, $runs, null, $backup);
            if ($data['commits'] === 0) {
                // A day without commits gets no file at all: an empty report is not a day's history.
                $empty++;

                continue;
            }
            file_put_contents($path, DailyReport::skeleton($data));
            $written++;
        }
        $this->line('створено '.$written.', лишено як є '.$kept.', без комітів '.$empty);
    }

    private function index(string $directory): void
    {
        $days = [];
        foreach ((array) glob($directory.'/*.md') as $path) {
            $name = basename((string) $path, '.md');
            if (preg_match('~^\d{4}-\d{2}-\d{2}$~', $name)) {
                $days[] = $name;
            }
        }
        rsort($days);

        $lines = ['# Денні звіти', '', 'Числа в кожному звіті — зміряні `docs:day` і заморожені тим днем; міркування дописані людиною.', 'Порядок: найновіший згори.', ''];
        foreach ($days as $date) {
            $lines[] = '- ['.DailyReport::title($date).']('.$date.'.md)';
        }
        file_put_contents($directory.'/README.md', implode("\n", $lines)."\n");
        $this->line('покажчик: '.count($days).' днів');
    }
}
