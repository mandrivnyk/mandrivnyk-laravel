<?php

namespace App\Support\Docs;

/**
 * docs/tasks/M-01-tasks-check-command.md, "Правила перевірки". Rules 1-9, 16, 17, 19, 21-30 are
 * blocking, 10-15 are warnings. Rule numbers are labels, not a priority.
 *
 * A defect is reported by exactly one rule, so one broken thing is one
 * blocker: an absent or empty required field is rule 6's (and only rule 6's, Вид and
 * Віха included), an unknown Вид/Віха value is rule 7's,
 * and the rules that read a field skip a card whose field is missing.
 */
final class TaskChecker
{
    /**
     * @param  ?string  $docsRoot  P-256: directory whose *.md files rule 27 reads; null = the rule does not run
     * @param  ?string  $orderNumberFormat  the order number format from the shop settings (rule 27 must not take
     *                                      `M-2050-X` for a card); null = the built-in default of the setting
     * @param  bool  $reportFreshness  P-378: run rule 30. Off for the report itself, which prints these findings: a report
     *                                 that listed its own staleness would be fresh the moment it was written and wrong about itself
     */
    public function __construct(
        private readonly ?string $docsRoot = null,
        private readonly ?string $orderNumberFormat = null,
        private readonly bool $reportFreshness = false,
        /** P-413: the dates for rule 15 only, when check() is called without them (the report must not start running rules 19-25). */
        private readonly ?TaskDates $retroDates = null,
    ) {}

    /**
     * P-413: rule 15 does not count a card CLOSED before this day. The rule appeared with P-413 on
     * 2026-10-20; 277 of the 307 warnings measured on 2026-10-21 were this one, and the retro of a
     * card closed a month ago cannot be filled in honestly after the fact (a plausible text is worse
     * than an empty field). The border is the closing date from the dates file, so no card is
     * edited: the rule knows the border, the files do not. One constant, not a setting (P-388).
     * A card without a close date (open, cancelled, no dates file, or a row with an empty date) is
     * NOT exempt: the rule speaks where it cannot tell.
     */
    public const RETRO_RULE_FROM = '2026-10-20';

    /** P-413: how many cards rule 15 skipped on the last check(): done before RETRO_RULE_FROM and with an empty retro. */
    public int $retroBeforeRule = 0;

    /**
     * Fields rule 6 demands: the bold "Обовʼязкові поля" line of TEMPLATE.md,
     * and a test fails if the two drift apart. Контекст, Межі and "Готово, коли"
     * stay optional: they live as body sections in the existing cards.
     * Після картки is not here on purpose: an empty one is warning 15, not a blocker.
     */
    /** P-261: card numbers from here up are placeholders in prose (`P-999`), never cards. */
    public const PLACEHOLDER_FROM = 900;

    public const REQUIRED = ['ID', 'Назва', 'Ярлик', 'Мета', 'Вид', 'Віха', 'Виконавець', 'Залежності', 'Статус'];

    /** @return list<Finding> */
    public function check(TaskCorpus $corpus, ?TaskDates $dates = null): array
    {
        $f = $corpus->loadFindings;
        $this->retroBeforeRule = 0;
        $cards = $corpus->cards;
        $byId = $corpus->byId();

        foreach ($cards as $card) {
            $this->ruleStatusCount($card, $f);
            $this->ruleStatusValue($card, $corpus, $f);
            $this->ruleId($card, $f);
            $this->ruleRequired($card, $f);
            $this->ruleKindAndMilestone($card, $corpus, $f);
            $this->ruleDependenciesExist($card, $byId, $f);
            $this->ruleFencesClosed($card, $f);
            $this->ruleReviewHasOwnerCheck($card, $f);
            $this->ruleBrowserCheckHasSummary($card, $f);
            $this->ruleReviewNamesWhere($card, $f);
            $this->ruleReopenNoteIsNotInStatus($card, $f);
        }

        $this->ruleBoardRows($corpus, $f);
        $this->ruleBoardMatchesCards($corpus, $f);
        $this->ruleCycles($cards, $byId, $f);

        foreach ($cards as $card) {
            $this->warnDoneOnUnfinished($card, $byId, $f);
            $this->warnUndefined($card, $f);
            $this->warnAwaitingHuman($card, $f);
            $this->warnReturnWithoutLink($card, $f);
            $this->warnEmptyRetro($card, $dates ?? $this->retroDates, $f);
        }
        $this->warnOverview($corpus, $f);
        $this->ruleOverviewMatchesCards($corpus, $f);
        $this->warnOverviewMissing($corpus, $f);
        $this->ruleTodoHasCode($corpus, $dates, $f);
        $this->ruleUnboundNamesCard($corpus, $dates, $f);
        $this->ruleDoneHasClosedDate($corpus, $dates, $f);
        $this->ruleOpenHasNoClosedDate($corpus, $dates, $f);
        $this->ruleClosedNotBeforeCreated($corpus, $dates, $f);
        $this->ruleDatesMatchCards($corpus, $dates, $f);
        $this->ruleCardReferencesExist($corpus, $f);
        $this->ruleRemainderWaitsForOpenCard($corpus, $f);
        if ($this->reportFreshness) {
            $this->ruleReportIsFresh($corpus, $f);
        }

        return $f;
    }

    /** Rule 1: exactly one `Статус:` line. Zero is rule 6's. */
    private function ruleStatusCount(TaskCard $card, array &$f): void
    {
        $lines = array_column($card->fields['Статус'] ?? [], 'line');
        if (count($lines) > 1) {
            $f[] = new Finding('1', Finding::BLOCK, $card->path, $lines[0],
                'duplicate [Статус:] lines '.implode(' and ', array_map(fn ($l) => "{$card->path}:{$l}", $lines)));
        }
    }

    /** Rule 2: the status (before the first parenthesis) belongs to the TEMPLATE.md list. */
    private function ruleStatusValue(TaskCard $card, TaskCorpus $corpus, array &$f): void
    {
        if ($corpus->template === null || $card->value('Статус') === '') {
            return;
        }
        if (! in_array($card->status(), $corpus->template->list('Статус'), true)) {
            $f[] = new Finding('2', Finding::BLOCK, $card->path, $card->line('Статус'),
                "status [{$card->status()}] is not one of: ".implode(', ', $corpus->template->list('Статус')));
        }
    }

    /** Rule 3, cards side: every card file has a row on the board. And the other way round. */
    private function ruleBoardRows(TaskCorpus $corpus, array &$f): void
    {
        if ($corpus->board === null) {
            return;
        }
        $rowIds = array_column($corpus->board->rows, 'id');

        foreach ($corpus->cards as $card) {
            if (! in_array($card->id, $rowIds, true)) {
                $f[] = new Finding('3', Finding::BLOCK, $card->path, $card->blockLine,
                    "card {$card->id} has no row on the board ({$corpus->board->path})");
            }
        }

        foreach ($corpus->board->rows as $row) {
            if ($row['cells'] < 4) {
                $f[] = new Finding('3', Finding::BLOCK, $corpus->board->path, $row['line'],
                    "malformed board row [{$row['id']}]: {$row['cells']} cells instead of 4");
            } elseif ($row['link'] === null) {
                $f[] = new Finding('3', Finding::BLOCK, $corpus->board->path, $row['line'],
                    "board row {$row['id']} has no link to a card file");
            } elseif (! is_file($corpus->dir.'/'.$row['link'])) {
                $f[] = new Finding('3', Finding::BLOCK, $corpus->board->path, $row['line'],
                    "board row {$row['id']} links to [{$row['link']}], which does not exist");
            }
        }
    }

    /** Rule 4: board title, executor and status equal the card's Ярлик and the normalised Виконавець and Статус. */
    private function ruleBoardMatchesCards(TaskCorpus $corpus, array &$f): void
    {
        if ($corpus->board === null) {
            return;
        }
        $byId = $corpus->byId();

        foreach ($corpus->board->rows as $row) {
            $card = $byId[$row['id']] ?? null;
            if ($card === null) {
                continue; // a row with no card is rule 3's
            }
            if ($card->label() !== '' && $row['title'] !== $card->label()) {
                $f[] = new Finding('4', Finding::BLOCK, $corpus->board->path, $row['line'],
                    "{$row['id']}: board title [{$row['title']}] != card Ярлик [{$card->label()}] ({$card->path}:{$card->line('Ярлик')})");
            }
            if ($card->value('Статус') !== '' && $row['status'] !== $card->status()) {
                $f[] = new Finding('4', Finding::BLOCK, $corpus->board->path, $row['line'],
                    "{$row['id']}: board status [{$row['status']}] != card status [{$card->status()}] ({$card->path}:{$card->line('Статус')})");
            }
            if ($card->value('Виконавець') !== '' && $row['executor'] !== $card->executor()) {
                $f[] = new Finding('4', Finding::BLOCK, $corpus->board->path, $row['line'],
                    "{$row['id']}: board executor [{$row['executor']}] != card executor [{$card->executor()}] ({$card->path}:{$card->line('Виконавець')})");
            }
        }
    }

    /** Rule 5: the ID in the field, in the file name and in the `#` heading agree. */
    private function ruleId(TaskCard $card, array &$f): void
    {
        if ($card->value('ID') !== '' && $card->value('ID') !== $card->id) {
            $f[] = new Finding('5', Finding::BLOCK, $card->path, $card->line('ID'),
                "field ID [{$card->value('ID')}] != file name ID [{$card->id}]");
        }
        if ($card->headingId !== $card->id) {
            $f[] = new Finding('5', Finding::BLOCK, $card->path, $card->headingLine,
                'heading ID ['.($card->headingId ?? 'none')."] != file name ID [{$card->id}]");
        }
    }

    /** Rule 6: required fields are present and non-empty. */
    private function ruleRequired(TaskCard $card, array &$f): void
    {
        if (! $card->hasBlock) {
            $f[] = new Finding('6', Finding::BLOCK, $card->path, 1, 'no fenced field block found in the file');

            return;
        }
        foreach (self::REQUIRED as $key) {
            if (! $card->has($key)) {
                $f[] = new Finding('6', Finding::BLOCK, $card->path, $card->blockLine, "required field [{$key}] is missing");
            } elseif ($card->value($key) === '') {
                $f[] = new Finding('6', Finding::BLOCK, $card->path, $card->line($key), "required field [{$key}] is empty");
            }
        }
    }

    /** Rule 7: Вид and Віха belong to their lists; an absent or empty one is rule 6's. */
    private function ruleKindAndMilestone(TaskCard $card, TaskCorpus $corpus, array &$f): void
    {
        if ($corpus->template === null || ! $card->hasBlock) {
            return;
        }
        foreach (['Вид', 'Віха'] as $key) {
            $allowed = $corpus->template->list($key);
            $value = $card->value($key);
            if ($value === '') {
                continue; // absent or empty is rule 6's
            }
            if (! in_array($value, $allowed, true)) {
                $f[] = new Finding('7', Finding::BLOCK, $card->path, $card->line($key),
                    "[{$key}] value [{$value}] is not one of: ".implode(', ', $allowed));
            }
        }
    }

    /** Rule 8: every `X-NN` token in Залежності is an existing card. */
    private function ruleDependenciesExist(TaskCard $card, array $byId, array &$f): void
    {
        foreach ($card->dependencyIds() as $dep) {
            if (! isset($byId[$dep])) {
                $f[] = new Finding('8', Finding::BLOCK, $card->path, $card->line('Залежності'),
                    "{$card->id} depends on unknown card [{$dep}]");
            }
        }
    }

    /**
     * Rule 16: the number of ``` lines is even, i.e. every fenced block is closed.
     * The message names every fence, so the reader sees which one has no partner.
     */
    private function ruleFencesClosed(TaskCard $card, array &$f): void
    {
        $lines = $card->fenceLines;
        if (count($lines) % 2 === 0) {
            return;
        }
        $f[] = new Finding('16', Finding::BLOCK, $card->path, $lines[0],
            'odd number of ``` lines ('.count($lines).'), a fenced block is not closed: '
            .implode(', ', array_map(fn ($l) => "{$card->path}:{$l}", $lines)));
    }

    /**
     * Rule 21 (P-180): a card waiting for the owner says where to look and what to check.
     * "Waiting" is the status `review` (the part before a parenthesis, like everywhere);
     * `done` cards are not asked, they were accepted without it. Missing heading and a
     * heading with nothing under it are the same defect: the owner's list would open onto
     * an empty line. What counts as nothing: whitespace and HTML comments only.
     */
    private function ruleReviewHasOwnerCheck(TaskCard $card, array &$f): void
    {
        if ($card->status() !== 'review') {
            return;
        }
        $heading = '## '.TaskCardParser::OWNER_CHECK_HEADING;
        if ($card->ownerCheck === null) {
            $f[] = new Finding('21', Finding::BLOCK, $card->path, $card->line('Статус'),
                "{$card->id} is [review] and has no [{$heading}] section: say where the owner goes and what to check");
        } elseif ($card->ownerCheck === '') {
            $f[] = new Finding('21', Finding::BLOCK, $card->path, $card->ownerCheckLine,
                "{$card->id} is [review] and its [{$heading}] section is empty");
        }
    }

    /**
     * Rule 26 (P-213): the owner's section names the place. Rule 21 asks for a non-empty
     * section; a section can be there and still not say where to go. It reads the same
     * field as rule 21 ($card->ownerCheck), so the acceptance section a reviewer adds
     * later under another heading is not looked at. A card with no section, or an empty
     * one, is rule 21's and is not reported twice.
     */
    private function ruleReviewNamesWhere(TaskCard $card, array &$f): void
    {
        if ($card->status() !== 'review' || $card->ownerCheck === null || $card->ownerCheck === '') {
            return;
        }
        if (OwnerCheckList::where($card->ownerCheck) === null) {
            $f[] = new Finding('26', Finding::BLOCK, $card->path, $card->ownerCheckLine,
                "{$card->id} is [review] and its [## ".TaskCardParser::OWNER_CHECK_HEADING.'] section has no [Де:] line with text: say where the owner goes (an address, a menu item, or "дивитися нічого — ..."), the list of checks is grouped by it');
        }
    }

    /**
     * Rule 28 (P-263): a browser-check section ends with the line the screen reads, so that the
     * owner's queue can tell "only reading is left" from "something is still yours" without
     * guessing at the prose. Any status: the section is there whatever became of the card.
     */
    private function ruleBrowserCheckHasSummary(TaskCard $card, array &$f): void
    {
        if ($card->browserCheck === null || BrowserCheck::summary($card->browserCheck) !== null) {
            return;
        }
        $f[] = new Finding('28', Finding::BLOCK, $card->path, $card->browserCheckLine,
            "{$card->id} has a [## ".TaskCardParser::BROWSER_CHECK_HEADING.'] section without exactly one closing line: end it with '
            .BrowserCheck::NOTHING_LINE.' or '.BrowserCheck::REMAINS_LINE.' (the queue on the Розробка screen is split by it)');
    }

    /** Rule 9: the dependency graph has no cycle. */
    private function ruleCycles(array $cards, array $byId, array &$f): void
    {
        $graph = [];
        foreach ($byId as $id => $card) {
            $graph[$id] = array_values(array_filter($card->dependencyIds(), fn ($d) => isset($byId[$d])));
        }
        ksort($graph);

        $color = [];
        $stack = [];
        $visit = function (string $u) use (&$visit, &$color, &$stack, $graph, $byId, &$f): void {
            $color[$u] = 1;
            $stack[] = $u;
            foreach ($graph[$u] as $v) {
                if (($color[$v] ?? 0) === 1) {
                    $chain = array_merge(array_slice($stack, (int) array_search($v, $stack, true)), [$v]);
                    $card = $byId[$chain[0]];
                    $f[] = new Finding('9', Finding::BLOCK, $card->path, $card->line('Залежності'),
                        'dependency cycle: '.implode(' -> ', $chain));
                } elseif (($color[$v] ?? 0) === 0) {
                    $visit($v);
                }
            }
            array_pop($stack);
            $color[$u] = 2;
        };

        foreach (array_keys($graph) as $id) {
            if (($color[$id] ?? 0) === 0) {
                $visit($id);
            }
        }
    }

    /** Rule 10 (warning): a done card whose dependency is not done. */
    private function warnDoneOnUnfinished(TaskCard $card, array $byId, array &$f): void
    {
        if ($card->status() !== 'done') {
            return;
        }
        foreach ($card->dependencyIds() as $dep) {
            if (isset($byId[$dep]) && $byId[$dep]->status() !== 'done') {
                $f[] = new Finding('10', Finding::WARN, $card->path, $card->line('Залежності'),
                    "{$card->id} is done, but its dependency {$dep} is [{$byId[$dep]->status()}]");
            }
        }
    }

    /** Rule 11 (warning with a count): Вид / Віха left as `невизначено`. */
    private function warnUndefined(TaskCard $card, array &$f): void
    {
        foreach (['Вид' => '11a', 'Віха' => '11b'] as $key => $rule) {
            if ($card->value($key) === 'невизначено') {
                $f[] = new Finding($rule, Finding::WARN, $card->path, $card->line($key), "{$card->id}: [{$key}] is невизначено");
            }
        }
    }

    /** Rule 13 (warning): cards waiting for a person. */
    private function warnAwaitingHuman(TaskCard $card, array &$f): void
    {
        if (in_array($card->status(), ['review', 'in progress'], true)) {
            $f[] = new Finding('13', Finding::WARN, $card->path, $card->line('Статус'), "{$card->id} is [{$card->status()}]");
        }
    }

    /** Rule 14 (warning with a count): доведення / дефект that names no card in Залежності. */
    private function warnReturnWithoutLink(TaskCard $card, array &$f): void
    {
        if (in_array($card->value('Вид'), ['доведення', 'дефект'], true) && $card->dependencyIds() === []) {
            $f[] = new Finding('14', Finding::WARN, $card->path, $card->line('Залежності'),
                "{$card->id} is [{$card->value('Вид')}] but Залежності names no card it returns to");
        }
    }

    /**
     * Rule 15 (warning with a count): empty `Після картки`. The field absent from the
     * block and the field present with an empty value are both "empty": value() is ''
     * either way, and the parser keeps `Після картки:` with nothing after it as a field
     * with value ''. Not a blocker (see TEMPLATE.md): the 14 empty ones measured on
     * 2026-09-30 would keep the command red until someone wrote 14 retros after the fact.
     */
    private function warnEmptyRetro(TaskCard $card, ?TaskDates $dates, array &$f): void
    {
        if ($card->value('Після картки') === '') {
            $closed = $dates?->rows[$card->id]['closed'] ?? null;
            if ($closed !== null && $closed->format('Y-m-d') < self::RETRO_RULE_FROM) {
                $this->retroBeforeRule++;

                return;
            }
            $f[] = new Finding('15', Finding::WARN, $card->path, $card->line('Після картки'),
                "{$card->id} has an empty [Після картки]");
        }
    }

    /** Rule 12 (warning with counts): done cards with no OVERVIEW entry, IDs with several. */
    private function warnOverview(TaskCorpus $corpus, array &$f): void
    {
        if (! is_file($corpus->dir.'/OVERVIEW.md')) {
            return;
        }
        foreach ($corpus->cards as $card) {
            if ($card->status() === 'done' && ! isset($corpus->overview[$card->id])) {
                $f[] = new Finding('12a', Finding::WARN, $card->path, $card->line('Статус'),
                    "{$card->id} is done, but {$corpus->overviewPath} has no `### {$card->id}` entry");
            }
        }
        foreach ($corpus->overview as $id => $lines) {
            if (count($lines) > 1) {
                $f[] = new Finding('12b', Finding::WARN, $corpus->overviewPath, $lines[0],
                    "{$id} has ".count($lines).' entries in OVERVIEW.md, at lines '.implode(', ', $lines));
            }
        }
    }

    /**
     * Rule 17: the `### ID — Ярлик · статус` heading in OVERVIEW.md equals the card's
     * Ярлик and normalised Статус. Same data as 12a/12b, read by the same loop in
     * TaskCorpus. A card with no entry is 12a's / 18's; a card with several entries
     * is compared at each of them.
     */
    private function ruleOverviewMatchesCards(TaskCorpus $corpus, array &$f): void
    {
        $byId = $corpus->byId();
        foreach ($corpus->overviewHeadings as $id => $entries) {
            $card = $byId[$id] ?? null;
            if ($card === null) {
                continue;
            }
            foreach ($entries as $e) {
                if ($e['status'] === null) {
                    $f[] = new Finding('17', Finding::BLOCK, $corpus->overviewPath, $e['line'],
                        "{$id}: OVERVIEW heading has no `· status` part (expected `### {$id} — Ярлик · статус`)");

                    continue;
                }
                // a status outside the list is rule 2's; one defect, one rule
                $statusKnown = $corpus->template === null || in_array($card->status(), $corpus->template->list('Статус'), true);
                if ($card->value('Статус') !== '' && $statusKnown && $e['status'] !== $card->status()) {
                    $f[] = new Finding('17', Finding::BLOCK, $corpus->overviewPath, $e['line'],
                        "{$id}: OVERVIEW status [{$e['status']}] != card status [{$card->status()}] ({$card->path}:{$card->line('Статус')})");
                }
                if ($card->label() !== '' && $e['label'] !== $card->label()) {
                    $f[] = new Finding('17', Finding::BLOCK, $corpus->overviewPath, $e['line'],
                        "{$id}: OVERVIEW title [{$e['label']}] != card Ярлик [{$card->label()}] ({$card->path}:{$card->line('Ярлик')})");
                }
            }
        }
    }

    /** Rule 18 (warning): a card that is not done has no OVERVIEW entry (done ones are 12a's). */
    private function warnOverviewMissing(TaskCorpus $corpus, array &$f): void
    {
        if (! is_file($corpus->dir.'/OVERVIEW.md')) {
            return;
        }
        foreach ($corpus->cards as $card) {
            if ($card->status() !== 'done' && ! isset($corpus->overview[$card->id])) {
                $f[] = new Finding('18', Finding::WARN, $card->path, $card->line('Статус'),
                    "{$card->id} is [{$card->status()}] and has no `### {$card->id}` entry in {$corpus->overviewPath}");
            }
        }
    }

    /**
     * Rule 19: a `todo` card has no code commit about it. "About it" is decided by
     * tools/task-dates.sh: the commit body opens with the card's ID and the commit
     * touches something outside docs/ (see the script header). The rule needs that
     * file: without it, or with a file of the older four-column format, it does not
     * run, and the command prints that as a skip with the reason (see
     * {@see self::todoRuleSkipReason()}). A card with no row in the file has no
     * commits yet and is passed over. One that never names its ID is invisible.
     *
     * M-18, in a field of its own since P-506: a card may be reopened on purpose after part
     * of its code landed, and then it carries `Перевідкрито: <хеш>`. That silences this
     * rule only when the hash is one of the commits the rule found itself — see
     * {@see TaskCard::reopenedAfter()} — so it cannot be used to hide a real gap.
     */
    private function ruleTodoHasCode(TaskCorpus $corpus, ?TaskDates $dates, array &$f): void
    {
        if (self::todoRuleSkipReason($dates, null) !== null) {
            return;
        }
        foreach ($corpus->cards as $card) {
            $row = $dates->rows[$card->id] ?? null;
            if ($card->status() !== 'todo' || $row === null || ($row['codeCommits'] ?? 0) === 0) {
                continue;
            }
            $found = implode(', ', $row['codeHashes']);

            // M-18: a card reopened on purpose says so in its own status, naming the commit
            // it was reopened after. The note is believed only when that commit is among the
            // ones this rule itself found: otherwise anything in brackets would hide the
            // finding, and the note has to prove the intent rather than be present (M-17).
            $reopened = $card->reopenedAfter();
            if ($reopened !== null) {
                foreach ($row['codeHashes'] as $hash) {
                    if (str_starts_with(mb_strtolower($hash), mb_substr($reopened, 0, 7))
                        || str_starts_with($reopened, mb_strtolower(mb_substr($hash, 0, 7)))) {
                        continue 2;
                    }
                }
                $f[] = new Finding('19', Finding::BLOCK, $card->path, $card->line('Статус'),
                    "{$card->id} is [todo] and says it was reopened after [{$reopened}], but that is not one of the commits with code found for it: {$found}. A note that names a commit nobody can see is not evidence of intent — name one of these, or the card is simply open over finished work");

                continue;
            }

            $f[] = new Finding('19', Finding::BLOCK, $card->path, $card->line('Статус'),
                "{$card->id} is [todo], but main already has {$row['codeCommits']} commit(s) with code that open with its ID: {$found}. Either the card is done, or the work was partly done: a person decides, the check changes nothing. If it was reopened on purpose, say so in its own field (P-506): `Перевідкрито:   <хеш одного з них>`");
        }
    }

    /** The hash comparison of rule 19, both ways, on the first seven characters: short matches full and full matches short. */
    private static function sameCommit(string $hash, string $noted): bool
    {
        return str_starts_with(mb_strtolower($hash), mb_substr($noted, 0, 7))
            || str_starts_with($noted, mb_strtolower(mb_substr($hash, 0, 7)));
    }

    /**
     * Rule 20 (M-17): a commit named a card in its SUBJECT, wrote code, and nothing bound
     * it to a card — neither the body rule of M-06 nor COMMITS.tsv. Rule 19 cannot catch
     * this: it counts the commits the same binding found, so a binding that did not happen
     * leaves it looking at zero and saying nothing, and a card can sit `todo` over finished
     * work with the board green. The naming is the evidence of intent; the intent that did
     * not land is what has to be shown.
     *
     * The subject and not the whole message, because a body that mentions a neighbour is a
     * mention by design (M-06): over the whole message the history of 2026-10-06 holds 49
     * such commits, none of which meant to attribute anything, against 0 for the subject.
     * The finding points at COMMITS.tsv, because that is where a commit already pushed is
     * settled; one still unpushed is better rewritten to open its body with the ID.
     */
    private function ruleUnboundNamesCard(TaskCorpus $corpus, ?TaskDates $dates, array &$f): void
    {
        if (self::unboundRuleSkipReason($dates, null) !== null) {
            return;
        }
        $path = TaskCorpus::displayPath($corpus->dir.'/COMMITS.tsv');
        foreach ($dates->unbound as $commit) {
            $ids = implode(', ', $commit['ids']);
            $first = $commit['ids'][0];
            $f[] = new Finding('20', Finding::BLOCK, $path, 1,
                "{$commit['hash']} names {$ids} in its subject [{$commit['subject']}] and is bound to no card: the link is the ID at the START of the first body line ({$first}. ...), not the subject. Rewrite the body if the commit is not pushed yet, or name it here as `{$commit['hash']}\t{$first}`");
        }
    }

    /**
     * Rules 22-25 (P-207) guard the CONTENT of the dates file, not the way it is built: they
     * read relations between its columns and the cards, never bytes, so the host/container
     * difference in row order (locale of the builder) cannot redden them, and none of them
     * runs git (M-03). Rule 22: a `done` card has a non-empty close date. A card whose status
     * is missing or outside the list is rule 2's / 6's, and a card with no row is rule 25's.
     * A file that is merely older than the last `done` commit trips this too: that is a
     * stale file and the remedy is to rebuild it (tools/task-dates.sh), which is why
     * `--write --board` refuses while 22, 24 or 25 is red. P-505, ADR 0038: rule 23 is NOT
     * one of those three any more - under it the file is right and a card's own text is
     * wrong, so the board is written with that row MARKED instead of not being written.
     */
    private function ruleDoneHasClosedDate(TaskCorpus $corpus, ?TaskDates $dates, array &$f): void
    {
        if (self::datesRulesSkipReason($dates, null) !== null) {
            return;
        }
        foreach ($corpus->cards as $card) {
            $row = $dates->rows[$card->id] ?? null;
            if ($row === null || ! $this->statusKnown($card, $corpus) || $card->status() !== 'done') {
                continue;
            }
            if ($row['closed'] === null) {
                $f[] = new Finding('22', Finding::BLOCK, $card->path, $card->line('Статус'),
                    "{$card->id} is [done], but its row in the dates file has an empty close date: either the file is older than the commit that closed the card (rebuild it: tools/task-dates.sh), or the column is damaged");
            }
        }
    }

    /**
     * Rule 23: a card that is not `done` has an empty close date. The column holds the date of
     * the FIRST commit where the card was `done` and keeps it for good, so a card reopened on
     * purpose legitimately has a date and a status other than `done`. Such a card says so in
     * its own field, `Перевідкрито: <хеш>` (P-506, M-18), and then it is passed, but
     * only when the hash is one of the card's code commits in the sixth column of the same
     * row (P-208) — the very test rule 19 applies, so the note proves the intent instead of
     * being present, and no git is needed. A card reopened without the note, or with a note
     * whose hash is not among them, is red, because from the data alone it cannot be told
     * from damage. It is red and BLOCKING (`check` returns 1), but since P-505 it no longer
     * vetoes `--write --board`: the file under this rule is sound, so the cost is a marked
     * row on the board (TaskBoardWriter::DISPUTED_MARK) rather than a publication neither
     * session can carry out - see ADR 0038. A card whose row lists NO code commit (docs-only history) has nothing the
     * note could name, so the note cannot exempt it either: the rule fails closed there and
     * says why, instead of believing a hash it cannot check.
     */
    private function ruleOpenHasNoClosedDate(TaskCorpus $corpus, ?TaskDates $dates, array &$f): void
    {
        if (self::datesRulesSkipReason($dates, null) !== null) {
            return;
        }
        foreach ($corpus->cards as $card) {
            $row = $dates->rows[$card->id] ?? null;
            if ($row === null || ! $this->statusKnown($card, $corpus) || $card->status() === 'done') {
                continue;
            }
            if ($row['closed'] === null) {
                continue;
            }
            $reopened = $card->reopenedAfter();
            if ($reopened === null) {
                $f[] = new Finding('23', Finding::BLOCK, $card->path, $card->line('Статус'),
                    "{$card->id} is [{$card->status()}], but its row has a close date ({$row['closed']->format('Y-m-d')}). If the card was reopened on purpose, say so in its own field (P-506): `Перевідкрито:   <хеш одного з кодових комітів картки>`; otherwise the column is damaged");

                continue;
            }
            foreach ($row['codeHashes'] as $hash) {
                if (self::sameCommit($hash, $reopened)) {
                    continue 2;
                }
            }
            $found = $row['codeHashes'] === [] ? 'none (the card has no commit with code in the dates file, so the note has nothing to name)' : implode(', ', $row['codeHashes']);
            $f[] = new Finding('23', Finding::BLOCK, $card->path, $card->line('Статус'),
                "{$card->id} is [{$card->status()}] with a close date ({$row['closed']->format('Y-m-d')}) and says it was reopened after [{$reopened}], but that is not one of the commits with code found for it: {$found}. A note that names a commit nobody can see is not evidence of intent — name one of these");
        }
    }

    /**
     * Rule 31 (P-506): the words «перевідкрито після» inside the `Статус` field are a
     * finding, and this rule is the reason the move was safe to make at all. Once
     * {@see TaskCard::reopenedAfter()} reads its own field, a note left in the status
     * would look exactly as it always did and mean NOTHING: rule 23 would redden a card
     * that has explained itself, and whoever read it would go hunting for a bad hash.
     * A silent no-op is worse than the defect, so the old form is loud instead.
     *
     * The channel itself stays open: a parenthesised comment is still just a comment
     * (`done (пункт 3 винесено в P-10)`), and only this one formula is red.
     */
    private function ruleReopenNoteIsNotInStatus(TaskCard $card, array &$f): void
    {
        if (preg_match('/перевідкрито\s+після/u', $card->value('Статус')) !== 1) {
            return;
        }

        $f[] = new Finding('31', Finding::BLOCK, $card->path, $card->line('Статус'),
            "{$card->id} keeps the reopen note inside its status [{$card->value('Статус')}], where it no longer does anything (P-506). Move the hash into a field of its own and leave the status clean: `Перевідкрито:   <хеш одного з кодових комітів картки>`. Any other parenthesised note stays a comment and is not touched.");
    }

    /** Rule 24: the close date is not earlier than the date the card appeared. Pure arithmetic on two columns. */
    private function ruleClosedNotBeforeCreated(TaskCorpus $corpus, ?TaskDates $dates, array &$f): void
    {
        if (self::datesRulesSkipReason($dates, null) !== null) {
            return;
        }
        foreach ($corpus->cards as $card) {
            $row = $dates->rows[$card->id] ?? null;
            if ($row !== null && $row['closed'] !== null && $row['closed'] < $row['created']) {
                $f[] = new Finding('24', Finding::BLOCK, $card->path, $card->blockLine,
                    "{$card->id}: close date {$row['closed']->format('Y-m-d')} is earlier than the date the card appeared {$row['created']->format('Y-m-d')}");
            }
        }
    }

    /** Rule 25: every card has a row in the dates file and every row has a card. Both sides, as rule 3. */
    private function ruleDatesMatchCards(TaskCorpus $corpus, ?TaskDates $dates, array &$f): void
    {
        if (self::datesRulesSkipReason($dates, null) !== null) {
            return;
        }
        $byId = $corpus->byId();
        foreach ($corpus->cards as $card) {
            if (! isset($dates->rows[$card->id])) {
                $malformed = $dates->skippedLines === [] ? '' : '; the file has malformed line(s) '.implode(', ', $dates->skippedLines).', one of them may be this card\'s row (a card added after the file was built gets a row with no date)';
                $f[] = new Finding('25', Finding::BLOCK, $card->path, $card->blockLine,
                    "card {$card->id} has no row in the dates file (rebuild it: tools/task-dates.sh){$malformed}");
            }
        }
        $ids = array_keys($dates->rows);
        sort($ids);
        foreach ($ids as $id) {
            if (! isset($byId[$id])) {
                $f[] = new Finding('25', Finding::BLOCK, 'docs/tasks/DATES.tsv', 1,
                    "the dates file has a row for [{$id}], which is not a card");
            }
        }
    }

    /**
     * Rule 27 (P-256): every card ID named anywhere in docs/**.md exists. Rule 8 reads only
     * Залежності; ADR 0031 named a card that was never created and lived a day on it. The
     * shape is TaskCard::ID_REFERENCE, the same as rule 8's. An order number has that shape
     * too (`M-2050-X`), so a match inside a string the order number format would produce
     * is not a reference; the head and suffix come from the setting, never from here.
     * P-261: the form alone catches every identifier in the world (`H-93700`, a hosting
     * invoice), so a token counts only when its letter is the prefix of some card on the
     * board (read from the cards' ID fields, never from file names and never listed here)
     * and its number is below 900 (900 and up are placeholders, never cards). Where a token
     * stands (backticks included) decides nothing: ADR 0031 named its missing card in backticks.
     * Reads files only, no git (M-03).
     */
    private function ruleCardReferencesExist(TaskCorpus $corpus, array &$f): void
    {
        if ($this->docsRoot === null || ! is_dir($this->docsRoot)) {
            return;
        }
        $byId = $corpus->byId();
        $prefixes = [];
        foreach ($corpus->cards as $card) {
            if (preg_match('/^([A-Z])-\d{2,}$/', $card->value('ID'), $pm) === 1) {
                $prefixes[$pm[1]] = true;
            }
        }
        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->docsRoot, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->isFile() && $file->getExtension() === 'md') {
                $files[] = $file->getPathname();
            }
        }
        sort($files, SORT_STRING);

        $orderPattern = OrderNumberShape::pattern($this->orderNumberFormat);

        foreach ($files as $path) {
            $text = (string) file_get_contents($path);
            if (! preg_match(TaskCard::ID_REFERENCE, $text)) {
                continue;
            }
            foreach (preg_split('/\r\n|\n/', $text) as $i => $line) {
                if (! preg_match_all(TaskCard::ID_REFERENCE, $line, $ids, PREG_OFFSET_CAPTURE)) {
                    continue;
                }
                $orders = [];
                if ($orderPattern !== null && preg_match_all($orderPattern, $line, $m, PREG_OFFSET_CAPTURE)) {
                    foreach ($m[0] as [$text0, $at]) {
                        $orders[] = [$at, $at + strlen($text0)];
                    }
                }
                $seen = [];
                foreach ($ids[0] as [$id, $at]) {
                    foreach ($orders as [$from, $to]) {
                        if ($at >= $from && $at < $to) {
                            continue 2;
                        }
                    }
                    if ((int) substr($id, 2) >= self::PLACEHOLDER_FROM || ! isset($prefixes[$id[0]])) {
                        continue;
                    }
                    if (! isset($byId[$id]) && ! isset($seen[$id])) {
                        $seen[$id] = true;
                        $f[] = new Finding('27', Finding::BLOCK, TaskCorpus::displayPath($path), $i + 1,
                            "names card [{$id}], which does not exist");
                    }
                }
            }
        }
    }

    /**
     * Rule 29 (P-371): a row of the remainder (docs/tasks/BACKLOG.md) whose blocker names a card
     * waits for that card, so the card must still be unfinished. BACKLOG is in NOT_CARDS, which
     * made every other check pass it by; its own rule (a row goes when it becomes a card) had no
     * guard and the volume diverged sixteen times. A done or cancelled card is no blocker.
     * A card that does not exist is rule 27's. Reads files only (M-03).
     */
    private function ruleRemainderWaitsForOpenCard(TaskCorpus $corpus, array &$f): void
    {
        $remainder = BacklogRemainder::load($corpus->dir);
        if ($remainder === null) {
            return;
        }
        $byId = $corpus->byId();
        foreach ($remainder->rows as $row) {
            foreach ($row['cards'] as $id) {
                $status = isset($byId[$id]) ? $byId[$id]->status() : null;
                if ($status === 'done' || $status === 'скасовано') {
                    $f[] = new Finding('29', Finding::BLOCK, TaskCorpus::displayPath($corpus->dir.'/'.BacklogRemainder::FILE), $row['line'],
                        "row [{$row['item']}] waits for [{$id}], which is {$status}: the blocker is gone, so the row is either done or has another blocker");
                }
            }
        }
    }

    /**
     * Rule 30 (P-378): REPORT.md is generated (`docs:tasks:report --out`) and stands in NOT_CARDS, so
     * nothing read it: on 2026-10-19 it said 64 cards for 19 days while the command said 414. The
     * rule compares the NUMBER on the line `Прочитано карток: N.` with the number of cards read, not the
     * file date (a date says nothing about the content). No file, or no such line, is not this rule's
     * (a directory without a report is no failure; a file with the line gone is reported). Reads files only (M-03).
     */
    private function ruleReportIsFresh(TaskCorpus $corpus, array &$f): void
    {
        $file = $corpus->dir.'/REPORT.md';
        if (! is_file($file)) {
            return;
        }
        $path = TaskCorpus::displayPath($file);
        $actual = count($corpus->cards);
        foreach (preg_split('/\R/u', (string) file_get_contents($file)) as $i => $line) {
            if (preg_match('/^Прочитано карток: (\d+)\.\s*$/u', $line, $m) === 1) {
                if ((int) $m[1] !== $actual) {
                    $f[] = new Finding('30', Finding::BLOCK, $path, $i + 1,
                        "the report says {$m[1]} cards read, the cards on disk are {$actual}: regenerate it (docs:tasks:report --dates=<file> --out docs/tasks/REPORT.md)");
                }

                return;
            }
        }
        $f[] = new Finding('30', Finding::BLOCK, $path, 1, 'no line `Прочитано карток: N.` in the report: the freshness cannot be told');
    }

    private function statusKnown(TaskCard $card, TaskCorpus $corpus): bool
    {
        return $card->value('Статус') !== ''
            && ($corpus->template === null || in_array($card->status(), $corpus->template->list('Статус'), true));
    }

    /** Why rules 22-25 cannot run, or null when they can: they need only the rows, so any file format will do. */
    public static function datesRulesSkipReason(?TaskDates $dates, ?string $reason): ?string
    {
        return $dates === null ? ($reason ?? 'файл дат не передано') : null;
    }

    /** Why rule 20 cannot run, or null when it can. A file built before M-17 carries no marker. */
    public static function unboundRuleSkipReason(?TaskDates $dates, ?string $reason): ?string
    {
        if ($dates === null) {
            return $reason ?? 'файл дат не передано';
        }
        if (! $dates->unboundScanned) {
            return 'файл дат зібраний до M-17 (немає рядка `!unbound-scan`), тож нуль знахідок і відсутність пошуку не відрізнити; перезбери його: tools/task-dates.sh';
        }

        return null;
    }

    /** Why rule 19 cannot run, or null when it can. $reason is the one from TaskDates::resolve(). */
    public static function todoRuleSkipReason(?TaskDates $dates, ?string $reason): ?string
    {
        if ($dates === null) {
            return $reason ?? 'файл дат не передано';
        }
        foreach ($dates->rows as $row) {
            if ($row['codeCommits'] === null) {
                return 'файл дат у старому форматі (4 колонки, без даних про коміти з кодом); перезбери його: tools/task-dates.sh';
            }
        }

        return null;
    }
}
