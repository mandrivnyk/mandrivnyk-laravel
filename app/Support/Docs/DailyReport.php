<?php

namespace App\Support\Docs;

use Carbon\CarbonImmutable;

/**
 * P-510: the measured half of a daily report. The owner's decision of 26.10 is to write one every day;
 * this is the INSTRUMENT, and it prints numbers only.
 *
 * The other half - what was disproved, where the time went, what worries us - is not derivable from
 * anything, and the card forbids inventing it. The skeleton leaves it to a person, named and empty.
 *
 * THE ONE RULE THAT MATTERS MOST. The run journal was born on 2026-10-12 (P-244); the project's first
 * commit is 2026-09-20. For the 21 days between them a «0 runs» would be a LIE: it would say «we ran no
 * tests then» where the truth is «nobody measured». So a day before the journal's first line prints a
 * NAMED ABSENCE, and a missing journal file prints a third thing again - that the instrument cannot see
 * the journal at all, which is not a statement about that day.
 */
class DailyReport
{
    /** Where the run journal is exported for the container to read (the host's own copy is outside it). */
    public const RUNS = 'storage/app/test-runs.tsv';

    public const DIRECTORY = 'docs/daily';

    /**
     * @return array{
     *   date: string, commits: int, code: int, docs: int, cards_written: list<string>, cards_closed: list<string>,
     *   runs: array{state: string, count: int, median: ?int, failed: int, since: ?string}
     * }
     */
    public static function of(string $date, string $root, ?string $runsPath = null, ?string $datesPath = null): array
    {
        $commits = self::commits($date, $root);

        return [
            'date' => $date,
            'commits' => count($commits),
            'code' => count(array_filter($commits, fn (array $c): bool => $c['code'])),
            'docs' => count(array_filter($commits, fn (array $c): bool => ! $c['code'])),
            'cards_written' => self::cards($date, $root, $datesPath, 1),
            'cards_closed' => self::cards($date, $root, $datesPath, 2),
            'runs' => self::runs($date, $root, $runsPath),
        ];
    }

    /**
     * The day's commits, each with whether it wrote CODE - the same test `tools/task-dates.sh` makes:
     * some file of the commit is neither `docs/`, nor `CLAUDE.md`, nor `.claude/`.
     *
     * @return list<array{hash: string, subject: string, code: bool}>
     */
    public static function commits(string $date, string $root): array
    {
        $next = CarbonImmutable::parse($date)->addDay()->toDateString();
        $log = self::git($root, ['log', '--since='.$date.' 00:00:00', '--until='.$next.' 00:00:00', '--pretty=format:%H%x09%s', '--date-order']);
        if ($log === null) {
            return [];
        }

        $commits = [];
        foreach (array_filter(explode("\n", $log)) as $line) {
            [$hash, $subject] = array_pad(explode("\t", $line, 2), 2, '');
            $files = self::git($root, ['show', '--pretty=format:', '--name-only', $hash]) ?? '';
            $code = false;
            foreach (array_filter(array_map('trim', explode("\n", $files))) as $file) {
                if (! str_starts_with($file, 'docs/') && $file !== 'CLAUDE.md' && ! str_starts_with($file, '.claude/')) {
                    $code = true;
                    break;
                }
            }
            $commits[] = ['hash' => substr($hash, 0, 7), 'subject' => $subject, 'code' => $code];
        }

        return $commits;
    }

    /**
     * Cards by their date in the dates file: column 1 is when the card appeared, column 2 the FIRST
     * closing. A card reopened and closed again does not count twice - the file keeps the first date,
     * and P-474 is exactly why the card says so.
     *
     * @return list<string>
     */
    private static function cards(string $date, string $root, ?string $datesPath, int $column): array
    {
        $path = $datesPath ?? $root.'/docs/tasks/DATES.tsv';
        if (! is_readable($path)) {
            return [];
        }
        $out = [];
        foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            if (str_starts_with($line, '#')) {
                continue;
            }
            $cells = explode("\t", $line);
            if (($cells[$column] ?? '') === $date && ($cells[0] ?? '') !== '') {
                $out[] = $cells[0];
            }
        }
        sort($out);

        return $out;
    }

    /**
     * Three states, and they are three different sentences:
     *
     * - `none` - the journal has no line that early: the instrument did not exist then (P-244);
     * - `unknown` - no journal file here at all: this says nothing about that day;
     * - `known` - the day's own numbers, zero included, and a zero here IS a statement.
     *
     * @return array{state: string, count: int, median: ?int, failed: int, since: ?string}
     */
    public static function runs(string $date, string $root, ?string $runsPath = null): array
    {
        $path = $runsPath ?? $root.'/'.self::RUNS;
        if (! is_readable($path)) {
            return ['state' => 'unknown', 'count' => 0, 'median' => null, 'failed' => 0, 'since' => null];
        }

        $since = null;
        $seconds = [];
        $failed = 0;
        foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            $cells = explode("\t", $line);
            $when = substr((string) ($cells[0] ?? ''), 0, 10);
            if (! preg_match('~^\d{4}-\d{2}-\d{2}$~', $when)) {
                continue;
            }
            // P-522: a row of the gate (host "gate") is not a test run: no seconds of tests, no red run.
            if (($cells[2] ?? '') === 'gate') {
                continue;
            }
            if ($since === null || $when < $since) {
                $since = $when;
            }
            if ($when !== $date) {
                continue;
            }
            if (preg_match('~^\d+$~', (string) ($cells[7] ?? ''))) {
                $seconds[] = (int) $cells[7];
            }
            if (($cells[9] ?? 'ok') !== 'ok') {
                $failed++;
            }
        }

        if ($since !== null && $date < $since) {
            return ['state' => 'none', 'count' => 0, 'median' => null, 'failed' => 0, 'since' => $since];
        }

        return ['state' => 'known', 'count' => count($seconds), 'median' => self::median($seconds), 'failed' => $failed, 'since' => $since];
    }

    /** @param  list<int>  $values */
    private static function median(array $values): ?int
    {
        if ($values === []) {
            return null;
        }
        sort($values);
        $middle = intdiv(count($values), 2);

        return count($values) % 2 === 1
            ? $values[$middle]
            : (int) round(($values[$middle - 1] + $values[$middle]) / 2);
    }

    /** @param  array<string, mixed>  $data  the result of {@see self::of()} */
    public static function skeleton(array $data): string
    {
        $runs = $data['runs'];
        $runLines = match ($runs['state']) {
            'none' => 'прогони збірки     — журналу прогонів тоді ще не існувало (перший рядок '.$runs['since'].', P-244),'
                ."\n".'                     тож про тести цього дня ПРИЛАДУ НЕМАЄ — це не нуль',
            'unknown' => 'прогони збірки     — журнал прогонів недоступний цьому прогонові команди'
                ."\n".'                     (експортуйте його у '.self::RUNS.'), тож число не друкується',
            default => mb_str_pad('прогони збірки', 19).str_pad((string) $runs['count'], 3, ' ', STR_PAD_LEFT)
                .($runs['median'] === null ? '' : '   медіана '.$runs['median'].' с')
                .($runs['failed'] > 0 ? '   невдалих '.$runs['failed'] : ''),
        };

        $number = fn (int $value): string => str_pad((string) $value, 3, ' ', STR_PAD_LEFT);
        $written = $data['cards_written'] === [] ? '  —' : $number(count($data['cards_written'])).'   '.implode(', ', $data['cards_written']);
        $closed = $data['cards_closed'] === [] ? '  —' : $number(count($data['cards_closed'])).'   '.implode(', ', $data['cards_closed']);

        return '# '.self::title($data['date'])."\n\n"
            ."## Зміряно\n\n"
            ."```\n"
            .mb_str_pad('коміти', 19).$number($data['commits']).'   ('.$data['code'].' з кодом, '.$data['docs'].' документних)'."\n"
            .mb_str_pad('картки написані', 19).$written."\n"
            .mb_str_pad('картки закриті', 19).$closed."\n"
            .$runLines."\n"
            ."```\n\n"
            ."## Що сталося\n\n"
            ."_Цей розділ пише людина: прилад друкує числа, міркувань він не виводить нізвідки (P-510)._\n";
    }

    public static function title(string $date): string
    {
        $months = ['січня', 'лютого', 'березня', 'квітня', 'травня', 'червня', 'липня', 'серпня', 'вересня', 'жовтня', 'листопада', 'грудня'];
        $day = CarbonImmutable::parse($date);

        return (int) $day->format('j').' '.$months[(int) $day->format('n') - 1].' '.$day->format('Y');
    }

    /** @return list<string> every date with at least one commit, oldest first */
    public static function daysWithCommits(string $root): array
    {
        $log = self::git($root, ['log', '--pretty=format:%ad', '--date=format:%Y-%m-%d']);
        if ($log === null) {
            return [];
        }
        $days = array_unique(array_filter(array_map('trim', explode("\n", $log))));
        sort($days);

        return array_values($days);
    }

    /** @param  list<string>  $arguments */
    private static function git(string $root, array $arguments): ?string
    {
        $command = 'git -C '.escapeshellarg($root).' '.implode(' ', array_map('escapeshellarg', $arguments)).' 2>/dev/null';
        $output = @shell_exec($command);

        return is_string($output) ? trim($output) : null;
    }
}
