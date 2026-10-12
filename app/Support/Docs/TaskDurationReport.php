<?php

namespace App\Support\Docs;

/**
 * P-246: the "how long did the runs take" subsection of report section 4.
 *
 * The numbers are the executors' own claims, copied from the `Duration:` trailers
 * through the seventh column of the dates file (tools/task-dates.sh, M-08). Nothing
 * here calls git, and nothing here is added to a card's age: the age is a fact from
 * git, the duration is a statement of the executor about himself (ADR 0030, item 4),
 * so the two never share a figure.
 *
 * The unit is a run: one code commit with a parseable `Duration:`. A card that took
 * two runs has two. Only closed (`done`) cards are read. A median is printed only
 * where a slice holds at least MIN_RUNS runs; the rest is named in words.
 */
final class TaskDurationReport
{
    /** Fewer runs than this and a median says nothing; the slice is named, not measured. */
    public const MIN_RUNS = 5;

    /** A run is an outlier when it lasted more than this many times the median of its kind. */
    public const OUTLIER_TIMES = 3;

    /**
     * @param  list<TaskCard>  $cards
     * @return string empty when the dates file carries no trailer column at all (the older format)
     */
    public function render(array $cards, TaskDates $dates): string
    {
        $hasTrailerColumn = false;
        foreach ($dates->rows as $r) {
            $hasTrailerColumn = $hasTrailerColumn || $r['work'] !== null;
        }
        if (! $hasTrailerColumn) {
            return '';
        }

        $done = [];
        foreach ($cards as $c) {
            if ($c->status() === 'done' && isset($dates->rows[$c->id])) {
                $done[$c->id] = $c;
            }
        }

        // Coverage, per closed card and per run.
        $withDuration = $withoutDuration = $withoutRuns = 0;
        $runs = [];
        $runsTotal = $runsGarbage = $runsUnsigned = 0;
        foreach ($done as $id => $c) {
            $work = $dates->rows[$id]['work'] ?? [];
            $has = false;
            foreach ($work as $w) {
                $runsTotal++;
                if ($w['duration'] === null) {
                    if ($w['durationText'] !== '') {
                        $runsGarbage++;
                    } else {
                        $runsUnsigned++;
                    }

                    continue;
                }
                $has = true;
                $runs[] = ['id' => $id, 'hash' => $w['hash'], 'seconds' => $w['duration'], 'agents' => $w['agents'], 'kind' => (string) $c->value('Вид'), 'milestone' => (string) $c->value('Віха')];
            }
            if ($work === []) {
                $withoutRuns++;
            } elseif ($has) {
                $withDuration++;
            } else {
                $withoutDuration++;
            }
        }
        $doneCount = count($done);

        $s = "\n### Тривалість прогонів — самозвіт виконавців\n\n";
        $s .= "**Це слова виконавця про себе, не вимір.** Тривалість береться з трейлера `Duration:` у комітах із кодом картки й перевірити її з git не можна. Вік картки вище — факт із git. Це дві різні величини з різних джерел: їх не додано, не порівняно й не зведено в одне число.\n\n";
        $s .= "Прогін = один код-коміт картки з розбірним `Duration:`. Читаються лише картки `done`. Медіана, не середнє. Розріз показано, лише коли в ньому не менше ".self::MIN_RUNS." прогонів.\n\n";

        $s .= "**Покриття:**\n\n";
        $s .= "- закритих карток з рядком у файлі дат: {$doneCount}\n";
        $s .= "- з тривалістю хоча б в одному прогоні: {$withDuration}\n";
        $s .= "- з код-комітами, але жоден не має розбірної тривалості: {$withoutDuration}\n";
        $s .= "- без код-комітів у файлі: {$withoutRuns}\n";
        $s .= '- код-комітів закритих карток: '.$runsTotal.'; з розбірною тривалістю: '.count($runs)."; без трейлера: {$runsUnsigned}; з нерозбірним значенням: {$runsGarbage}\n\n";

        if ($runs === []) {
            return $s."Медіана не визначена: прогонів із тривалістю немає.\n";
        }

        $all = array_column($runs, 'seconds');
        $s .= '- медіана за всіма: '.self::human(self::median($all)).' по '.count($runs).' прогонах із '.$withDuration.' карток; '
            .($doneCount - $withDuration).' з '.$doneCount." закритих карток у цю медіану не входять, бо тривалості не мають\n\n";

        // By agent: a run with several agents has one duration for all of them, so it is
        // not split between them and not counted for either.
        $byAgent = [];
        $shared = $anonymous = 0;
        foreach ($runs as $r) {
            if (count($r['agents']) > 1) {
                $shared++;
            } elseif ($r['agents'] === []) {
                $anonymous++;
            } else {
                $byAgent[preg_replace('/\s*\(.*$/', '', $r['agents'][0])][] = $r['seconds'];
            }
        }
        $s .= "**За агентом** (за назвою перед дужкою; прогон з кількома агентами не ділиться між ними й тут не стоїть: {$shared}; без `Agent:` — {$anonymous}):\n\n";
        $s .= $this->slice($byAgent, 'Агент');

        $byKind = $byMilestone = [];
        foreach ($runs as $r) {
            $byKind[$r['kind'] === '' ? '(порожньо)' : $r['kind']][] = $r['seconds'];
            $byMilestone[$r['milestone'] === '' ? '(порожньо)' : $r['milestone']][] = $r['seconds'];
        }
        $s .= "\n**За видом картки:**\n\n".$this->slice($byKind, 'Вид');
        $s .= "\n**За віхою картки:**\n\n".$this->slice($byMilestone, 'Віха');

        // Outliers: against the median of the run's own kind, where the kind has enough runs.
        $limit = [];
        foreach ($byKind as $kind => $secs) {
            if (count($secs) >= self::MIN_RUNS) {
                $limit[$kind] = self::median($secs);
            }
        }
        $out = [];
        $unjudged = 0;
        foreach ($runs as $r) {
            $kind = $r['kind'] === '' ? '(порожньо)' : $r['kind'];
            if (! isset($limit[$kind])) {
                $unjudged++;

                continue;
            }
            if ($r['seconds'] > self::OUTLIER_TIMES * $limit[$kind]) {
                $out[] = $r + ['median' => $limit[$kind]];
            }
        }
        usort($out, fn (array $a, array $b) => [$b['seconds'] / $b['median'], $a['id'], $a['hash']] <=> [$a['seconds'] / $a['median'], $b['id'], $b['hash']]);

        $s .= "\n**Викиди** = прогін, що тривав довше за ".self::OUTLIER_TIMES.' медіани свого виду картки; поріг три, бо вдвічі довший прогін — звичайний розкид, а втричі довший вже не схожий на ту саму роботу. '
            .($unjudged > 0 ? "Прогонів у видах, де їх менше ".self::MIN_RUNS.", не оцінено: {$unjudged}. " : '')
            ."Від більшого відношення до меншого.\n\n";
        if ($out === []) {
            return $s."- викидів немає (0)\n";
        }
        $s .= "| Картка | коміт | тривалість (самозвіт) | медіана виду | разів |\n|---|---|---|---|---|\n";
        foreach ($out as $r) {
            $s .= sprintf("| %s | %s | %s | %s | %s |\n", $r['id'], $r['hash'], self::human($r['seconds']), self::human($r['median']), number_format($r['seconds'] / $r['median'], 1, '.', ''));
        }

        return $s."\nВикидів: ".count($out).".\n";
    }

    /** @param  array<string, list<int>>  $groups */
    private function slice(array $groups, string $label): string
    {
        uksort($groups, fn ($a, $b) => [count($groups[$b]), $a] <=> [count($groups[$a]), $b]);
        $enough = array_filter($groups, fn (array $g) => count($g) >= self::MIN_RUNS);
        $few = array_diff_key($groups, $enough);

        $s = '';
        if ($enough !== []) {
            $s .= "| {$label} | прогонів | медіана (самозвіт) | найдовший (самозвіт) |\n|---|---|---|---|\n";
            foreach ($enough as $name => $secs) {
                $s .= sprintf("| %s | %d | %s | %s |\n", $name, count($secs), self::human(self::median($secs)), self::human(max($secs)));
            }
        }
        if ($few !== []) {
            $named = [];
            foreach ($few as $name => $secs) {
                $named[] = $name.' ('.count($secs).')';
            }
            $s .= ($enough === [] ? '' : "\n").'Замало даних для медіани (менше '.self::MIN_RUNS.' прогонів): '.implode(', ', $named).".\n";
        }

        return $s;
    }

    /** @param  list<int>  $values */
    public static function median(array $values): int
    {
        sort($values);
        $n = count($values);

        return (int) round($n % 2 === 1 ? $values[intdiv($n, 2)] : ($values[$n / 2 - 1] + $values[$n / 2]) / 2);
    }

    public static function human(int $seconds): string
    {
        $h = intdiv($seconds, 3600);
        $m = intdiv($seconds % 3600, 60);
        $sec = $seconds % 60;
        $parts = array_filter([$h > 0 ? "{$h} год" : '', $m > 0 ? "{$m} хв" : '', $sec > 0 ? "{$sec} с" : '']);

        return $parts === [] ? '0 с' : implode(' ', $parts);
    }
}
