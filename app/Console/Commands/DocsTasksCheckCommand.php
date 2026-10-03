<?php

namespace App\Console\Commands;

use App\Support\Docs\Finding;
use App\Support\Docs\TaskBoardWriter;
use App\Support\Docs\TaskChecker;
use App\Support\Docs\TaskCorpus;
use App\Support\Docs\TaskDates;
use Illuminate\Console\Command;

/**
 * docs/tasks/M-01-tasks-check-command.md: cards and the board are filled in
 * by hand in two places and drifted apart four times running. This reads
 * `docs/tasks/*.md`, compares them, and exits 1 on any blocking mismatch.
 * Warnings never change the exit code. It reads files only: no database,
 * no git. Like `user:staff` it lives in `app/Console/Commands`, which
 * Laravel discovers by itself, so it is not listed in AppServiceProvider.
 */
class DocsTasksCheckCommand extends Command
{
    protected $signature = 'docs:tasks:check
        {--path= : Directory with the cards (defaults to docs/tasks; used by the tests)}
        {--dates= : TSV from tools/task-dates.sh; rule 19 (a todo card with code in main) needs it and is printed as skipped without it}
        {--write : Regenerate the board table from the cards (into --path only, unless --board is given)}
        {--board : Allow --write on the real docs/tasks (a review action)}';

    protected $description = 'Check task cards against each other and against the board in docs/tasks/README.md';

    /** rule => [severity, title] in print order. */
    private const GROUPS = [
        'input' => [Finding::BLOCK, 'Вхідні файли (README.md, TEMPLATE.md, OVERVIEW.md) читаються'],
        '1' => [Finding::BLOCK, 'Рівно один рядок «Статус:» у картці'],
        '2' => [Finding::BLOCK, 'Значення «Статус» з переліку TEMPLATE.md'],
        '3' => [Finding::BLOCK, 'Картка <-> рядок дошки, обидва напрямки'],
        '4' => [Finding::BLOCK, 'Заголовок, Виконавець і Статус на дошці = Ярлик і нормалізовані поля картки'],
        '5' => [Finding::BLOCK, 'ID у полі = ID у назві файлу й у заголовку'],
        '6' => [Finding::BLOCK, 'Обовʼязкові поля присутні й непорожні'],
        '7' => [Finding::BLOCK, 'Вид і Віха з переліків'],
        '8' => [Finding::BLOCK, 'Залежності посилаються на наявні картки'],
        '9' => [Finding::BLOCK, 'Цикли в графі залежностей'],
        '16' => [Finding::BLOCK, 'Кожен огороджений блок ``` закритий (парна кількість фенсів)'],
        '17' => [Finding::BLOCK, 'Заголовок запису в OVERVIEW.md = Ярлик і Статус картки'],
        '19' => [Finding::BLOCK, 'Картка todo без коміта з кодом, що відкривається її ID'],
        '10' => [Finding::WARN, 'Картка done, залежність не done'],
        '11a' => [Finding::WARN, 'Вид: невизначено'],
        '11b' => [Finding::WARN, 'Віха: невизначено'],
        '12a' => [Finding::WARN, 'Картка done без запису в OVERVIEW.md'],
        '12b' => [Finding::WARN, 'ID з кількома записами в OVERVIEW.md'],
        '18' => [Finding::WARN, 'Картка не done без запису в OVERVIEW.md'],
        '13' => [Finding::WARN, 'Чекає на людину (review, in progress)'],
        '14' => [Finding::WARN, 'доведення / дефект без картки в Залежності'],
        '15' => [Finding::WARN, 'Порожнє «Після картки»'],
    ];

    public function handle(): int
    {
        $path = $this->option('path');
        $dir = $path !== null && $path !== '' ? (string) $path : base_path('docs/tasks');

        if (! is_dir($dir)) {
            $this->error("Directory [{$dir}] does not exist.");

            return self::FAILURE;
        }

        [$dates, $datesReason] = TaskDates::resolve($this->option('dates') === null ? null : (string) $this->option('dates'));
        $skipped = ['19' => TaskChecker::todoRuleSkipReason($dates, $datesReason)];

        if ($this->option('write')) {
            if ($this->option('board') && $skipped['19'] !== null) {
                $this->error('--write --board is refused: rule 19 (a todo card with code already in main) cannot run — '.$skipped['19'].'. The board is what people trust, and it must not be generated while a rule is skipped. Build the dates file on the host and pass it: `tools/task-dates.sh > storage/app/task-dates.tsv`, then `docker compose exec app php artisan docs:tasks:check --write --board --dates=storage/app/task-dates.tsv`.');

                return self::FAILURE;
            }

            if (! $this->option('board') && TaskBoardWriter::isProtected($dir, base_path('docs/tasks'))) {
                $this->error('--write on the real docs/tasks is refused: regenerating the board is a review action. Add --board to do it on purpose, or point --path at another directory.');

                return self::FAILURE;
            }

            $corpus = TaskCorpus::load($dir);
            if (! (new TaskBoardWriter)->write($corpus)) {
                $this->error('No board table found in README.md: nothing to regenerate.');

                return self::FAILURE;
            }
            $this->line('Board regenerated: '.TaskCorpus::displayPath($dir.'/README.md'));
        }

        $corpus = TaskCorpus::load($dir);
        $findings = (new TaskChecker)->check($corpus, $dates);

        $blocking = 0;
        $warnings = 0;

        foreach (self::GROUPS as $rule => [$severity, $title]) {
            $group = array_values(array_filter($findings, fn (Finding $f) => $f->rule === (string) $rule));
            $label = $severity === Finding::BLOCK ? 'блокувальне' : 'попередження';
            if (($skipped[(string) $rule] ?? null) !== null) {
                $this->line(sprintf('[%s] %s (%s): пропущено — %s', $rule, $title, $label, $skipped[(string) $rule]));

                continue;
            }
            $this->line(sprintf('[%s] %s (%s): %d', $rule, $title, $label, count($group)));
            foreach ($group as $finding) {
                $this->line("    {$finding->location()} — {$finding->message}");
            }
        }

        // Findings not tied to a listed rule (unreadable inputs) still count.
        foreach ($findings as $finding) {
            $finding->severity === Finding::BLOCK ? $blocking++ : $warnings++;
        }

        $this->newLine();
        $skippedCount = count(array_filter($skipped, fn ($reason) => $reason !== null));
        if ($skippedCount > 0) {
            $numbered = count(array_unique(array_map(fn ($r) => (int) $r, array_filter(array_keys(self::GROUPS), fn ($r) => $r !== 'input'))));
            $this->line(sprintf(
                'прочитано %d карток; блокувальних розбіжностей %d із %d правил; %d пропущено (перевірка неповна); попереджень %d',
                count($corpus->cards), $blocking, $numbered, $skippedCount, $warnings,
            ));
        } else {
            $this->line(sprintf(
                'прочитано %d карток; блокувальних розбіжностей %d; попереджень %d',
                count($corpus->cards), $blocking, $warnings,
            ));
        }

        return $blocking > 0 ? self::FAILURE : self::SUCCESS;
    }
}
