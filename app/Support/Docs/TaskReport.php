<?php

namespace App\Support\Docs;

use DateTimeImmutable;

/**
 * docs/tasks/M-03-tasks-report.md: the six-section status report. Every derived
 * number is printed with its formula. Cards come from the M-01 parser
 * (TaskCorpus); the checker's warnings feed section 6, so the two commands
 * cannot disagree. The output carries no file paths (only IDs), so the same
 * cards always give the same bytes.
 */
final class TaskReport
{
    private const CANCELLED = 'скасовано';

    /** Warning rules shown in section 6 (13 is section 5). */
    private const PROBLEM_RULES = ['10', '11a', '11b', '12a', '12b', '14', '15'];

    /** @param  list<Finding>  $findings */
    public function render(
        TaskCorpus $corpus,
        array $findings,
        ?TaskDates $dates,
        ?string $datesSkipReason,
        DateTimeImmutable $today,
        int $retroBeforeRule = 0,
    ): string {
        $cards = array_values($corpus->byId());
        usort($cards, fn (TaskCard $a, TaskCard $b) => strcmp($a->id, $b->id));

        $kinds = $corpus->template?->list('Вид') ?? [];
        $milestones = $corpus->template?->list('Віха') ?? [];

        $out = ["# Звіт про стан робіт\n", 'Прочитано карток: '.count($cards).".\n"];
        $out[] = $this->milestones($cards, $milestones, $kinds);
        if (($remainder = $this->remainder($corpus, $cards)) !== '') {
            $out[] = $remainder;
        }
        $out[] = $this->kinds($cards, $kinds);
        $out[] = $this->returns($cards);
        $out[] = $this->time($cards, $dates, $datesSkipReason, $today);
        $out[] = $this->waiting($cards);
        $out[] = $this->problems($corpus, $cards, $findings, $kinds, $milestones, $retroBeforeRule);

        return implode("\n", $out);
    }

    private function isOpen(TaskCard $c): bool
    {
        return ! in_array($c->status(), ['done', self::CANCELLED], true);
    }

    /** @param  list<string>  $ids */
    private function ids(array $ids): string
    {
        return $ids === [] ? '—' : implode(', ', $ids);
    }

    /** @param  list<TaskCard>  $cards */
    private function milestones(array $cards, array $milestones, array $kinds): string
    {
        $s = "## 1. Віхи\n\n";
        $s .= "Порядок віх — з TEMPLATE.md (порядок ADR 0008). відкрито = усього − done − скасовано; «у review» — підмножина відкритих.\n\n";
        $s .= "| Віха | усього | done | скасовано | відкрито | у review | відкриті картки |\n|---|---|---|---|---|---|---|\n";

        foreach ($milestones as $m) {
            $in = array_values(array_filter($cards, fn (TaskCard $c) => $c->value('Віха') === $m));
            $open = array_values(array_filter($in, fn (TaskCard $c) => $this->isOpen($c)));
            $s .= sprintf("| %s | %d | %d | %d | %d | %d | %s |\n", $m, count($in),
                count(array_filter($in, fn (TaskCard $c) => $c->status() === 'done')),
                count(array_filter($in, fn (TaskCard $c) => $c->status() === self::CANCELLED)),
                count($open),
                count(array_filter($in, fn (TaskCard $c) => $c->status() === 'review')),
                $this->ids(array_map(fn (TaskCard $c) => $c->id, $open)));
        }

        $s .= "\nРозбивка віхи за видом (усього карток, з усіма статусами):\n\n";
        $s .= '| Віха | '.implode(' | ', $kinds)." |\n|---|".str_repeat('---|', count($kinds))."\n";
        foreach ($milestones as $m) {
            $row = [];
            foreach ($kinds as $k) {
                $row[] = count(array_filter($cards, fn (TaskCard $c) => $c->value('Віха') === $m && $c->value('Вид') === $k));
            }
            $s .= "| {$m} | ".implode(' | ', $row)." |\n";
        }

        return $s;
    }

    /**
     * P-371: the remainder is not cards. "How much is left" has two answers that are not the same
     * thing, so the report prints both with their formulas and never one under that name. The
     * second is printed only where the directory has a BACKLOG.md to count.
     *
     * @param  list<TaskCard>  $cards
     */
    private function remainder(TaskCorpus $corpus, array $cards): string
    {
        $remainder = BacklogRemainder::load($corpus->dir);
        if ($remainder === null) {
            return '';
        }

        $total = count($cards);
        $done = count(array_filter($cards, fn (TaskCard $c) => $c->status() === 'done'));
        $cancelled = count(array_filter($cards, fn (TaskCard $c) => $c->status() === self::CANCELLED));
        $open = $total - $done - $cancelled;

        $by = [];
        foreach ($remainder->bySection() as $section => $n) {
            $by[] = "{$section} {$n}";
        }

        $s = "### Скільки лишилося: два різні числа\n\n";
        $s .= "- відкритих карток: {$open} = {$total} усього − {$done} done − {$cancelled} скасовано (робота, що вже має «Готово, коли»)\n";
        $s .= '- пунктів залишку: '.$remainder->count().' = рядків таблиць у BACKLOG.md з колонкою «Блокувальник», довідник блокувальників не рахується (робота, що ще не стала карткою'.($by === [] ? '' : '; за розділами: '.implode(', ', $by)).")\n\n";
        $s .= "Це різні величини: пункт залишку не є карткою, а відкрита картка не є пунктом залишку. Жодне з двох чисел саме по собі не відповідає на «скільки лишилося».\n";

        return $s;
    }

    /** @param  list<TaskCard>  $cards */
    private function kinds(array $cards, array $kinds): string
    {
        $s = "## 2. Види\n\n| Вид | карток |\n|---|---|\n";
        foreach ($kinds as $k) {
            $s .= "| {$k} | ".count(array_filter($cards, fn (TaskCard $c) => $c->value('Вид') === $k))." |\n";
        }

        $isReturn = fn (TaskCard $c) => in_array($c->value('Вид'), ['доведення', 'дефект'], true);
        $alive = fn (TaskCard $c) => $c->status() !== self::CANCELLED;
        $total = count($cards);
        $process = count(array_filter($cards, fn (TaskCard $c) => $c->value('Вид') === 'процес'));
        $cancelled = count(array_filter($cards, fn (TaskCard $c) => $c->value('Вид') !== 'процес' && ! $alive($c)));
        $num = count(array_filter($cards, fn (TaskCard $c) => $isReturn($c) && $alive($c)));
        $den = count(array_filter($cards, fn (TaskCard $c) => $c->value('Вид') !== 'процес' && $alive($c)));

        $s .= "\n**Частка повернень** = (доведення + дефект) / (усі картки, крім «процес» і «скасовано»); скасована картка не входить ні в чисельник, ні в знаменник.\n\n";
        $s .= "- чисельник: {$num} (доведення + дефект, не скасовані)\n";
        $s .= "- знаменник: {$den} = {$total} усього − {$process} процес − {$cancelled} скасованих не-процес\n";
        $s .= '- частка: '.($den === 0 ? 'не визначена (знаменник 0)' : "{$num} / {$den} = ".number_format($num / $den * 100, 1, '.', '').'%')."\n";

        return $s;
    }

    /** @param  list<TaskCard>  $cards */
    private function returns(array $cards): string
    {
        $s = "## 3. Куди повертаємось\n\n";
        $s .= "Для кожної картки: скільки карток «доведення»/«дефект» (не скасованих) називають її в Залежності. Від більшого до меншого, за рівних — за ID.\n\n";

        $by = [];
        foreach ($cards as $c) {
            if (in_array($c->value('Вид'), ['доведення', 'дефект'], true) && $c->status() !== self::CANCELLED) {
                foreach ($c->dependencyIds() as $dep) {
                    $by[$dep][] = $c->id;
                }
            }
        }
        if ($by === []) {
            return $s."Повернень немає.\n";
        }

        $labels = [];
        foreach ($cards as $c) {
            $labels[$c->id] = $c->label();
        }
        uksort($by, fn ($a, $b) => [count($by[$b]), $a] <=> [count($by[$a]), $b]);

        $s .= "| Картка | повернень | які |\n|---|---|---|\n";
        foreach ($by as $id => $returning) {
            $s .= sprintf("| %s %s | %d | %s |\n", $id, $labels[$id] ?? '(немає такої картки)', count($returning), implode(', ', $returning));
        }

        return $s;
    }

    /** @param  list<TaskCard>  $cards */
    private function time(array $cards, ?TaskDates $dates, ?string $skipReason, DateTimeImmutable $today): string
    {
        $s = "## 4. Час\n\n";
        if ($dates === null) {
            return $s.'**Розділ пропущено:** '.($skipReason ?? 'файл дат не передано').".\n";
        }

        $s .= 'Дати з файлу, зібраного tools/task-dates.sh; «сьогодні» = '.$today->format('Y-m-d').". Дні — повні календарні.\n\n";
        if ($dates->skippedLines !== []) {
            $s .= 'Рядків файлу дат не розібрано: '.count($dates->skippedLines).' (рядки '.implode(', ', $dates->skippedLines).").\n\n";
        }

        $byId = [];
        foreach ($cards as $c) {
            $byId[$c->id] = $c;
        }
        $unknown = array_values(array_diff(array_keys($dates->rows), array_keys($byId)));
        $noRow = array_values(array_diff(array_keys($byId), array_keys($dates->rows)));
        $s .= 'Карток без рядка в файлі дат: '.count($noRow).($noRow ? ' ('.implode(', ', $noRow).')' : '')
            .'; рядків файлу для невідомих карток: '.count($unknown).($unknown ? ' ('.implode(', ', $unknown).')' : '').".\n\n";

        $closed = [];
        foreach ($dates->rows as $id => $r) {
            if ($r['closed'] !== null && isset($byId[$id])) {
                $closed[$id] = $r;
            }
        }
        $s .= "**Закрито за тижнями** = картки, де в файлі є дата закриття (перший коміт із «Статус: done»), за тижнем цієї дати; тижні без закриттів між першим і останнім показано нулем.\n\n";
        if ($closed === []) {
            $s .= "Закритих карток з датою немає.\n\n";
        } else {
            $weeks = [];
            foreach ($closed as $id => $r) {
                $weeks[$r['closed']->modify('monday this week')->format('Y-m-d')][] = $id;
            }
            ksort($weeks);
            $cursor = new DateTimeImmutable((string) array_key_first($weeks));
            $last = new DateTimeImmutable((string) array_key_last($weeks));
            $s .= "| Тиждень (понеділок) | закрито | картки |\n|---|---|---|\n";
            for (; $cursor <= $last; $cursor = $cursor->modify('+7 days')) {
                $ids = $weeks[$cursor->format('Y-m-d')] ?? [];
                sort($ids);
                $s .= sprintf("| %s (%s) | %d | %s |\n", $cursor->format('Y-m-d'), $cursor->format('o-\WW'), count($ids), $this->ids($ids));
            }
            $s .= "\n";
        }
        $doneNoDate = array_values(array_map(fn (TaskCard $c) => $c->id, array_filter($cards, fn (TaskCard $c) => $c->status() === 'done' && ! isset($closed[$c->id]))));
        $s .= 'Карток `done` без дати закриття в файлі: '.count($doneNoDate).($doneNoDate ? ' ('.implode(', ', $doneNoDate).')' : '').".\n\n";

        $days = [];
        foreach ($closed as $r) {
            $days[] = (int) $r['created']->diff($r['closed'])->format('%r%a');
        }
        sort($days);
        $n = count($days);
        $s .= "**Медіана днів від появи до done** = медіана (дата закриття − дата першого коміту) по картках, що мають дату закриття; без дати закриття не входять. Медіана, не середнє.\n\n";
        if ($n === 0) {
            $s .= "- медіана: не визначена (закритих карток з датою немає)\n";
        } else {
            $median = $n % 2 === 1 ? $days[intdiv($n, 2)] : ($days[$n / 2 - 1] + $days[$n / 2]) / 2;
            $s .= "- медіана: {$median} дн. по {$n} закритих; значення: ".implode(', ', $days)."\n";
        }

        $open = array_values(array_filter($cards, fn (TaskCard $c) => $this->isOpen($c) && isset($dates->rows[$c->id])));
        $age = fn (TaskCard $c) => (int) $dates->rows[$c->id]['created']->diff($today)->format('%r%a');
        $s .= "\n**Найдовша відкрита** = серед карток не `done` і не `скасовано` та з рядком у файлі дат найбільше (сьогодні − дата першого коміту).\n\n";
        if ($open === []) {
            $s .= "- відкритих карток з датою немає\n";
        } else {
            usort($open, fn (TaskCard $a, TaskCard $b) => [$age($b), $a->id] <=> [$age($a), $b->id]);
            $c = $open[0];
            $s .= sprintf("- %s %s: відкрита %d дн. (з %s), статус %s\n", $c->id, $c->label(), $age($c), $dates->rows[$c->id]['created']->format('Y-m-d'), $c->status());
        }

        $s .= "\n**У review довше трьох днів** = картки зі статусом `review`, у яких (сьогодні − дата першого коміту) > 3. У файлі дат немає дати входу в review, тож вік рахується від появи картки, а не від переходу в review.\n\n";
        $stale = array_values(array_filter($cards, fn (TaskCard $c) => $c->status() === 'review' && isset($dates->rows[$c->id]) && $age($c) > 3));
        if ($stale === []) {
            $s .= "- таких немає (0)\n";
        } else {
            foreach ($stale as $c) {
                $s .= sprintf("- %s %s: %d дн. від появи\n", $c->id, $c->label(), $age($c));
            }
        }

        return $s.(new TaskDurationReport)->render($cards, $dates);
    }

    /** @param  list<TaskCard>  $cards */
    private function waiting(array $cards): string
    {
        $s = "## 5. Чекає на людину\n\nКартки зі статусом `review` та `in progress`.\n\n";
        $rows = array_values(array_filter($cards, fn (TaskCard $c) => in_array($c->status(), ['review', 'in progress'], true)));
        if ($rows === []) {
            return $s."Таких карток немає (0).\n";
        }
        usort($rows, fn (TaskCard $a, TaskCard $b) => [$a->status(), $a->id] <=> [$b->status(), $b->id]);
        $s .= "| Картка | статус | виконавець |\n|---|---|---|\n";
        foreach ($rows as $c) {
            $s .= "| {$c->id} {$c->label()} | {$c->status()} | {$c->executor()} |\n";
        }

        return $s;
    }

    /**
     * @param  list<TaskCard>  $cards
     * @param  list<Finding>  $findings
     */
    private function problems(TaskCorpus $corpus, array $cards, array $findings, array $kinds, array $milestones, int $retroBeforeRule = 0): string
    {
        $s = "## 6. Проблеми\n\nТі самі попередження, що їх бачить `docs:tasks:check` (правило 13 — розділ 5).\n\n";

        $blocking = count(array_filter($findings, fn (Finding $f) => $f->severity === Finding::BLOCK));
        $s .= "- блокувальних розбіжностей у `docs:tasks:check`: {$blocking}\n";

        $outKind = array_values(array_map(fn (TaskCard $c) => $c->id, array_filter($cards, fn (TaskCard $c) => ! in_array($c->value('Вид'), $kinds, true))));
        $outMile = array_values(array_map(fn (TaskCard $c) => $c->id, array_filter($cards, fn (TaskCard $c) => ! in_array($c->value('Віха'), $milestones, true))));
        $s .= '- карток із «Вид» поза переліком або порожнім (у розділах 1-2 вони не пораховані): '.count($outKind).' ('.$this->ids($outKind).")\n";
        $s .= '- карток із «Віха» поза переліком або порожньою: '.count($outMile).' ('.$this->ids($outMile).")\n";

        $titles = [
            '10' => 'картка done, залежність не done',
            '11a' => 'Вид: невизначено',
            '11b' => 'Віха: невизначено',
            '12a' => 'картка done без запису в OVERVIEW.md',
            '12b' => 'ID з кількома записами в OVERVIEW.md',
            '14' => 'доведення / дефект без картки в Залежності',
            '15' => 'порожнє «Після картки»',
        ];
        foreach (self::PROBLEM_RULES as $rule) {
            $ids = [];
            foreach ($findings as $f) {
                if ($f->rule !== $rule) {
                    continue;
                }
                $id = TaskCardParser::idFromFileName(basename($f->path)) ?? (preg_match('/^([A-Z]-\d{2,})/', $f->message, $m) ? $m[1] : '?');
                $ids[$id.($rule === '12b' ? ' (записів: '.count($corpus->overview[$id] ?? []).')' : '')] = true;
            }
            $ids = array_keys($ids);
            sort($ids);
            $s .= "- {$titles[$rule]} [{$rule}]: ".count($ids).' ('.$this->ids($ids).")\n";
            if ($rule === '15') {
                $s .= '- написаних до правила 15 (закритих до '.TaskChecker::RETRO_RULE_FROM.', у попередженнях не рахуються) [15]: '.$retroBeforeRule."\n";
            }
        }

        return $s;
    }
}
