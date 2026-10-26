<?php

namespace App\Console\Commands;

use App\Support\Docs\Finding;
use App\Support\Docs\OrderNumberShape;
use App\Support\Docs\OwnerCheckList;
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
 * no git. Like `user:role` it lives in `app/Console/Commands`, which
 * Laravel discovers by itself, so it is not listed in AppServiceProvider.
 */
class DocsTasksCheckCommand extends Command
{
    protected $signature = 'docs:tasks:check
        {--path= : Directory with the cards (defaults to docs/tasks; used by the tests)}
        {--dates= : TSV from tools/task-dates.sh; rule 19 (a todo card with code in main) needs it and is printed as skipped without it}
        {--docs= : Directory whose *.md files rule 27 reads for card IDs (defaults to docs when --path is not given; with --path and no --docs the rule does not look at any tree, so fixtures stay as they are)}
        {--write : Regenerate the board table and the owner-checks list (OWNER-CHECKS.md) from the cards (into --path only, unless --board is given)}
        {--board : Allow --write on the real docs/tasks (a review action); also copies --dates to DATES.tsv beside the cards unless that file is newer}';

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
        '20' => [Finding::BLOCK, 'Коміт назвав картку в заголовку й не навʼязався до жодної'],
        '21' => [Finding::BLOCK, 'Картка review без непорожнього розділу «Перевірка власником»'],
        '22' => [Finding::BLOCK, 'Картка done без дати закриття у файлі дат'],
        '23' => [Finding::BLOCK, 'Картка не done з датою закриття (без поля «Перевідкрито»)'],
        '24' => [Finding::BLOCK, 'Дата закриття раніша за дату появи картки'],
        '25' => [Finding::BLOCK, 'Картка <-> рядок файлу дат, обидва напрямки'],
        '26' => [Finding::BLOCK, 'Картка review без рядка «Де» у розділі «Перевірка власником»'],
        '27' => [Finding::BLOCK, 'Кожен ID картки, названий у docs/**.md, існує (номер замовлення не береться за ID)'],
        '28' => [Finding::BLOCK, 'Розділ «Перевірка в браузері» без рядка підсумку («Власникові не лишається нічого.» або «Лишається власникові:»)'],
        '29' => [Finding::BLOCK, 'Рядок залишку (BACKLOG.md) чекає на картку, яка вже done або скасована'],
        '30' => [Finding::BLOCK, 'Число карток у REPORT.md = число карток, яке дає docs:tasks:report'],
        '31' => [Finding::BLOCK, 'Примітка «перевідкрито після» у полі Статус замість поля Перевідкрито'],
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

    /** P-207: rules that read the content of the dates file. */
    private const DATES_RULES = ['22', '23', '24', '25'];

    /**
     * P-505, ADR 0038: of those four, the ones whose red says the dates FILE cannot be trusted, and a
     * file that lies damages EVERY row - so the board is not written from it. Rule 23 is deliberately
     * NOT here: under it the file is right and ONE card's own text is wrong, which costs that row a mark
     * on the board instead of costing both sessions the publication. It stays blocking all the same:
     * `check` returns 1 while it is red, so the gate before a push does not soften.
     */
    private const BOARD_VETO_RULES = ['22', '24', '25'];

    public function handle(): int
    {
        $path = $this->option('path');
        $dir = $path !== null && $path !== '' ? (string) $path : base_path('docs/tasks');

        if (! is_dir($dir)) {
            $this->error("Directory [{$dir}] does not exist.");

            return self::FAILURE;
        }

        [$dates, $datesReason] = TaskDates::resolve($this->option('dates') === null ? null : (string) $this->option('dates'));
        $skipped = [
            '19' => TaskChecker::todoRuleSkipReason($dates, $datesReason),
            '20' => TaskChecker::unboundRuleSkipReason($dates, $datesReason),
        ];
        foreach (self::DATES_RULES as $rule) {
            $skipped[$rule] = TaskChecker::datesRulesSkipReason($dates, $datesReason);
        }

        if ($this->option('write')) {
            if ($this->option('board') && $skipped['19'] !== null) {
                $this->error('--write --board is refused: rule 19 (a todo card with code already in main) cannot run — '.$skipped['19'].'. The board is what people trust, and it must not be generated while a rule is skipped. Build the dates file on the host and pass it: `tools/task-dates.sh > storage/app/task-dates.tsv`, then `docker compose exec app php artisan docs:tasks:check --write --board --dates=storage/app/task-dates.tsv`.');

                return self::FAILURE;
            }

            // P-505: one check for both questions below - what vetoes the write, and which rows are disputed.
            $written = TaskCorpus::load($dir);
            $writeFindings = $this->checker($dir)->check($written, $dates);

            if ($this->option('board')) {
                $bad = array_filter($writeFindings, fn (Finding $x) => in_array($x->rule, self::BOARD_VETO_RULES, true));
                if ($bad !== []) {
                    $this->error('--write --board is refused: the dates file does not agree with the cards ('.count($bad).' finding(s) of rules '.implode(', ', self::BOARD_VETO_RULES).', first: '.reset($bad)->message.'). A file older than the last commit that closed a card looks exactly like this: rebuild it with tools/task-dates.sh on the host and pass it again. Run the check without --write to see them all. Rule 23 is NOT among these on purpose (ADR 0038, P-505): there the file is right and one card claims a status its own history does not explain, so that row is MARKED on the board instead of stopping the publication for both sessions - and the check still returns 1 for it.');

                    return self::FAILURE;
                }
            }

            if (! $this->option('board') && TaskBoardWriter::isProtected($dir, base_path('docs/tasks'))) {
                $this->error('--write on the real docs/tasks is refused: regenerating the board is a review action. Add --board to do it on purpose, or point --path at another directory.');

                return self::FAILURE;
            }

            $corpus = $written;
            if (! (new TaskBoardWriter)->write($corpus, self::disputedRows($corpus, $writeFindings))) {
                $this->error('No board table found in README.md: nothing to regenerate.');

                return self::FAILURE;
            }
            $this->line('Board regenerated: '.TaskCorpus::displayPath($dir.'/README.md'));

            (new OwnerCheckList)->write($corpus);
            $this->line('Owner checks regenerated: '.TaskCorpus::displayPath($dir.'/'.OwnerCheckList::FILE));

            if ($this->option('board')) {
                $this->publishDates((string) $this->option('dates'), $dates, $dir.'/DATES.tsv');
            }
        }

        $corpus = TaskCorpus::load($dir);
        $checker = $this->checker($dir);
        $findings = $checker->check($corpus, $dates);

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
            if ((string) $rule === '15') {
                $this->line($dates === null
                    ? '    межа за датою не застосована: немає файлу дат (--dates), тож правило рахує всі картки'
                    : sprintf('    написаних до правила (закритих до %s): %d — не рахуються в попередженнях', TaskChecker::RETRO_RULE_FROM, $checker->retroBeforeRule));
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

    /**
     * P-505: the rows the board marks - every card with a finding of rule 23. Matched by the finding's
     * path, which rule 23 fills with the card's own path, so nothing is parsed out of a message.
     *
     * @param  list<Finding>  $findings
     * @return array<string, string>  card id => rule number
     */
    private static function disputedRows(TaskCorpus $corpus, array $findings): array
    {
        $paths = array_column(array_filter($findings, fn (Finding $f) => $f->rule === '23'), 'path');
        $disputed = [];
        foreach ($corpus->cards as $card) {
            if (in_array($card->path, $paths, true)) {
                $disputed[$card->id] = '23';
            }
        }

        return $disputed;
    }

    /** P-256: rule 27 reads the docs tree (null = it reads none) and the order number format; the format is read, never created. */
    private function checker(string $dir): TaskChecker
    {
        $docs = $this->option('docs');
        $root = $docs !== null && $docs !== '' ? (string) $docs
            : ($this->option('path') !== null && $this->option('path') !== '' ? null : base_path('docs'));

        return new TaskChecker($root, OrderNumberShape::formatFromSettings(), true);
    }

    /**
     * docs/tasks/M-10: `--write --board --dates=<file>` also puts that file at
     * `<dir>/DATES.tsv`, so the screen's file is refreshed by the same ritual as the
     * board. Never backwards: the stamps (`# built <ISO time>`) are compared as instants,
     * and a file that is older, or carries no stamp so that its age cannot be shown,
     * is not written; the command says so. Replacing a stampless target with a stamped
     * file is allowed: it cannot make the screen older. No git here (M-03).
     */
    private function publishDates(string $source, TaskDates $given, string $target): void
    {
        $label = TaskCorpus::displayPath($target);

        if (realpath($source) !== false && realpath($source) === realpath($target)) {
            $this->line("{$label}: not rewritten, --dates already points at it.");

            return;
        }
        if ($given->builtAt === null) {
            $this->warn("{$label}: NOT updated. The file passed in --dates has no `# built <time> HEAD <hash>` line, so its age is unknown and it could make the screen older. Rebuild it with tools/task-dates.sh.");

            return;
        }

        $current = null;
        if (is_file($target)) {
            try {
                $current = TaskDates::fromFile($target)->builtAt;
            } catch (\RuntimeException) {
                $current = null;
            }
        }
        if ($current !== null && $given->builtAt < $current) {
            $this->warn(sprintf(
                '%s: NOT updated. The file passed in --dates was built %s, older than the one already there (%s).',
                $label, $given->builtAt->format(DATE_ATOM), $current->format(DATE_ATOM),
            ));

            return;
        }

        $tmp = $target.'.tmp'.bin2hex(random_bytes(3));
        if (file_put_contents($tmp, (string) file_get_contents($source)) === false || ! rename($tmp, $target)) {
            @unlink($tmp);
            $this->warn("{$label}: NOT updated, the file could not be written.");

            return;
        }
        $this->line(sprintf('Dates updated: %s (built %s%s).', $label, $given->builtAt->format(DATE_ATOM), $given->builtOn !== null ? ', HEAD '.$given->builtOn : ''));
    }
}
