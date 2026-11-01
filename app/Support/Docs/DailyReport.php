<?php

namespace App\Support\Docs;

use App\Modules\Rental\ShopTime;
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
 * the journal at all, which is not a statement about that day. P-587 closed the same hole at the other
 * end: an export written three days ago says nothing about today either, and until then it said «0».
 */
class DailyReport
{
    /** Where the run journal is exported for the container to read (the host's own copy is outside it). */
    public const RUNS = 'storage/app/test-runs.tsv';

    /**
     * P-559, repointed by P-572: where the HOST leaves the state of the MANUAL DISK (tools/backup-state.sh, which reads the
     * trace that tools/backup-disk.sh and tools/backup-restore-check.sh leave). The container sees neither the copies nor the
     * disk - and the disk is unmounted most of the time, so even the host cannot look at it.
     */
    public const BACKUP = 'storage/app/backup-state.tsv';

    public const DIRECTORY = 'docs/daily';

    /**
     * @return array{
     *   date: string, commits: int, code: int, docs: int, cards_written: list<string>, cards_closed: list<string>,
     *   runs: array{state: string, count: int, median: ?int, failed: int, since: ?string},
     *   backup: array<string, mixed>, working_server: array<string, mixed>
     * }
     */
    public static function of(string $date, string $root, ?string $runsPath = null, ?string $datesPath = null, ?string $backupPath = null, ?\Closure $askWorkingServer = null): array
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
            'backup' => self::backup($date, $root, $backupPath),
            'working_server' => self::workingServer($date, $askWorkingServer),
        ];
    }

    /**
     * P-565: how many test databases lie on the WORKING server, where none should and where the sweep never
     * goes. Three sentences, as with the backup: `past` (a photograph of now says nothing about another
     * day), `unknown` (nobody could ask: NOT «0»), `known` (the number, zero included - a zero is a statement).
     *
     * @param  ?\Closure  $ask  returns the count or null; absent means nobody asked
     * @return array<string, mixed>
     */
    public static function workingServer(string $date, ?\Closure $ask = null): array
    {
        if ($date !== ShopTime::dateString()) {
            return ['state' => 'past'];
        }
        $count = $ask ? $ask() : null;

        return $count === null ? ['state' => 'unknown'] : ['state' => 'known', 'count' => $count];
    }

    /**
     * P-559: the backup, in FOUR sentences that must not be told apart by a missing line:
     *
     * - `past` - the report is for a day that is not today: the state is a photograph of the moment it was asked, so it says
     *   nothing about that day (the same honesty as `none` for the run journal);
     * - `unknown` - nobody asked today (no file, a file of another day, or a damaged one): NOT «there is no copy» and NOT «all is
     *   well» - the third thing, which is the disease of a silent absence turned inside out;
     * - `none` - asked today, and there is no copy: the word «НЕМАЄ», because an empty place reads as «all is well»;
     * - `have` - the date of the disk's newest copy, and the date a restore from it was PROVEN
     *   (tools/backup-restore-check.sh), which is what «it reached another machine» became when P-572 pointed the line at
     *   the manual disk: the disk lies in the same flat, so «another machine» was never the thing worth printing.
     *
     * «Today» and the day of the answer are taken at the shop's clock ({@see ShopTime}), not our own.
     *
     * @return array<string, mixed>
     */
    public static function backup(string $date, string $root, ?string $path = null): array
    {
        if ($date !== ShopTime::dateString()) {
            return ['state' => 'past'];
        }
        $path ??= $root.'/'.self::BACKUP;
        $line = is_readable($path) ? trim((string) (file($path, FILE_IGNORE_NEW_LINES)[0] ?? '')) : '';
        if ($line === '') {
            return ['state' => 'unknown', 'why' => 'файла немає'];
        }
        $cells = explode("\t", $line);
        try {
            $checked = CarbonImmutable::parse($cells[0]);
            $copy = ($cells[1] ?? '') === 'none' ? null : CarbonImmutable::parse($cells[1] ?? '');
            $offsite = in_array($cells[2] ?? '', ['', 'no'], true) ? null : CarbonImmutable::parse($cells[2]);
        } catch (\Throwable) {
            return ['state' => 'unknown', 'why' => 'файл ушкоджений'];
        }
        if (! preg_match('~^\d+$~', $cells[3] ?? '')) {
            return ['state' => 'unknown', 'why' => 'файл ушкоджений'];
        }
        if (ShopTime::dateOf($checked) !== $date) {
            return ['state' => 'unknown', 'why' => 'останній запит був '.ShopTime::format($checked)];
        }
        if ($copy === null) {
            return ['state' => 'none', 'checked' => $checked, 'message' => $cells[4] ?? ''];
        }

        return ['state' => 'have', 'checked' => $checked, 'copy' => $copy, 'offsite' => $offsite, 'ok' => $cells[3] === '0', 'message' => $cells[4] ?? ''];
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

        /*
         * P-587: the UPPER edge of the journal, which until this card did not exist.
         *
         * The lower one was named from the start (`since`): a day before the journal's first line prints a named
         * absence, because «0 runs» there would be a lie about three weeks of work. The upper edge is the same lie
         * from the other side, and on 2026-11-01 it was told: the export in storage/app had frozen on 10-29 (nobody
         * copies it by hand twice), so the report printed «прогони збірки 0» for a day with 33 runs in the host's
         * journal.
         *
         * What tells «the export is stale» from «today, and nobody has run anything yet» is NOT the last row - a
         * quiet day has no row either - but WHEN THE FILE WAS WRITTEN. That is the same shape as the backup line's
         * `checked` (P-559): a photograph is only about the moment it was taken.
         */
        $asOf = @filemtime($path);
        if ($asOf !== false && ShopTime::dateOf(CarbonImmutable::createFromTimestamp($asOf)) < $date) {
            return ['state' => 'stale', 'count' => 0, 'median' => null, 'failed' => 0, 'since' => null,
                'as_of' => CarbonImmutable::createFromTimestamp($asOf)];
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
            // P-587: the export is older than the day asked for, so it says nothing about it - and nothing is not nought.
            'stale' => 'прогони збірки     — журнал прогонів відстав: копію для читання оновлено '
                .ShopTime::format($runs['as_of']).','
                ."\n".'                     тож про цей день вона не каже нічого — це не нуль'
                ."\n".'                     (копію оновлює кожен прогін через tools/test-parallel.sh і tools/verify.sh)',
            default => mb_str_pad('прогони збірки', 19).str_pad((string) $runs['count'], 3, ' ', STR_PAD_LEFT)
                .($runs['median'] === null ? '' : '   медіана '.$runs['median'].' с')
                .($runs['failed'] > 0 ? '   невдалих '.$runs['failed'] : ''),
        };

        $backup = $data['backup'];
        $pad = "\n".str_repeat(' ', 21);
        $backupLine = mb_str_pad('резерв', 19).match ($backup['state']) {
            'past' => '— на цей день стан резерву не міряли: знімок береться у день звіту',
            'unknown' => '— НЕВІДОМО: сьогодні стан не питали ('.$backup['why'].')'
                .$pad.'це не «немає» і не «усе гаразд»; спитати: tools/backup-state.sh на хості, копія: tools/backup-disk.sh',
            'none' => '— НЕМАЄ: жодної копії диска ('.($backup['message'] !== '' ? $backup['message'] : 'слід диска порожній').')'
                // P-588 put the manual disk into docs/backups.md, so the advice may point at a document again:
                // P-572 took that pointer away precisely because the document described only the timer that is
                // not installed here.
                .$pad.'що робити: під\'єднати диск і зробити копію — tools/backup-disk.sh, docs/backups.md',
            default => '— остання копія '.ShopTime::format($backup['copy']).' (ручний диск)'
                .', доведене відновлення: '.($backup['offsite'] === null ? 'НІ' : ShopTime::format($backup['offsite']))
                .($backup['ok'] ? '' : $pad.'увага: '.($backup['message'] !== '' ? $backup['message'] : 'tools/backup-restore-check.sh')),
        };

        $working = $data['working_server'];
        $workingLine = mb_str_pad('тестові бази', 19).match ($working['state']) {
            'past' => '— на цей день не міряли: знімок береться у день звіту',
            'unknown' => '— робочий сервер не відповів, число невідоме; це не «0»',
            default => $working['count'] === 0
                ? '— на робочому сервері 0: там їх і не має бути'
                : '— на робочому сервері '.$working['count'].': їх там бути не повинно, мітла їх не дістає'
                    ."\n".str_repeat(' ', 21).'прибирає людина: runs:leftovers не працює на робочому сервері (P-565)',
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
            .$backupLine."\n"
            .$workingLine."\n"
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
