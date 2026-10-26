<?php

namespace App\Support\Docs;

use DateTimeImmutable;
use RuntimeException;

/**
 * The TSV built on the host by `tools/task-dates.sh`:
 * `<ID> <first commit date> <first "Статус: done" date, or empty> <commit count>`,
 * optionally followed by `<code commit count> <their short hashes, comma-separated>`
 * (docs/tasks/M-06-check-against-repo.md, rule 19). A four-column row is the older
 * format: it carries no code-commit data, and rule 19 says so instead of guessing.
 * The newest format adds a seventh column, the executor's self-reported trailers of
 * those commits (docs/tasks/M-08-agent-trailers.md; the format is in the header of
 * tools/task-dates.sh), parsed by {@see self::parseTrailers()}. Older rows carry no
 * trailer data at all, which is `null`, not an empty list.
 * Besides the card rows the file carries M-17's lines: `!unbound-scan`, written whenever
 * the script looked at all, and one `!unbound <hash> <ID>,<ID>... <subject>` per commit
 * that named a card in its subject and was bound to none. The marker is what tells "none
 * found" from "built before M-17": without it the rule says it is skipped instead of
 * printing a green zero.
 * The PHP side never calls git: it only reads this file.
 *
 * Age and duration are kept apart on purpose (ADR 0030): `created` and `closed` come
 * from git and can be checked; `work` (agents, duration) is the executor's own claim
 * and cannot. Nothing here adds one to the other.
 */
final class TaskDates
{
    /**
     * @param  array<string, array{created: DateTimeImmutable, closed: ?DateTimeImmutable, commits: int, codeCommits: ?int, codeHashes: list<string>, work: ?list<array{hash: string, agents: list<string>, duration: ?int, durationText: string}>}>  $rows  by card ID
     * @param  list<int>  $skippedLines  line numbers that are not a well-formed row
     */
    public function __construct(
        public readonly array $rows,
        public readonly array $skippedLines,
        /** When tools/task-dates.sh built the file (P-81: the screen prints it); null when the file carries no stamp. */
        public readonly ?DateTimeImmutable $builtAt = null,
        /** The short hash of HEAD the file was built on, from the same stamp. */
        public readonly ?string $builtOn = null,
        /**
         * M-17: commits that named a card in the subject and are bound to none.
         *
         * @var list<array{hash: string, ids: list<string>, subject: string}>
         */
        public readonly array $unbound = [],
        /** Whether the file carries the `!unbound-scan` marker, i.e. the script looked. */
        public readonly bool $unboundScanned = false,
    ) {}

    /**
     * The file for the checks that need it: the file, or the reason it is not there.
     *
     * @return array{0: ?TaskDates, 1: ?string}
     */
    public static function resolve(?string $path): array
    {
        if ($path === null || $path === '') {
            return [null, 'файл дат не передано (--dates=<шлях>; збирається на хості: tools/task-dates.sh)'];
        }
        try {
            return [self::fromFile($path), null];
        } catch (RuntimeException $e) {
            return [null, $e->getMessage()];
        }
    }

    /** @throws RuntimeException when the file is not readable; the report prints the reason */
    public static function fromFile(string $path): self
    {
        if (! is_file($path) || ! is_readable($path)) {
            throw new RuntimeException("файл дат [{$path}] не читається");
        }

        $rows = [];
        $skipped = [];
        $builtAt = null;
        $builtOn = null;
        $unbound = [];
        $unboundScanned = false;
        foreach (preg_split('/\r\n|\n/', (string) file_get_contents($path)) as $i => $line) {
            if (trim($line) === '') {
                continue;
            }
            if ($line[0] === '#') {
                // `# built <ISO 8601 time> HEAD <short hash>` (P-81); any other comment is ignored.
                if (preg_match('/^#\s*built\s+(\S+)(?:\s+HEAD\s+([0-9a-f]+))?\s*$/', $line, $m)) {
                    $time = DateTimeImmutable::createFromFormat(DATE_ATOM, $m[1]);
                    $builtAt = $time !== false ? $time : null;
                    $builtOn = $m[2] ?? null;
                }

                continue;
            }
            if ($line === '!unbound-scan') {
                $unboundScanned = true;

                continue;
            }
            if (str_starts_with($line, "!unbound\t")) {
                $parts = explode("\t", $line);
                $ids = array_values(array_filter(explode(',', $parts[2] ?? '')));
                if (! preg_match('/^[0-9a-f]{7,40}$/', $parts[1] ?? '') || $ids === []) {
                    $skipped[] = $i + 1;

                    continue;
                }
                $unbound[] = ['hash' => $parts[1], 'ids' => $ids, 'subject' => $parts[3] ?? ''];

                continue;
            }
            $cols = explode("\t", $line);
            $shaped = in_array(count($cols), [4, 6, 7, 9], true);
            $created = $shaped ? self::date($cols[1]) : null;
            $closed = $shaped && $cols[2] !== '' ? self::date($cols[2]) : null;
            if ($created === null || ($cols[2] !== '' && $closed === null)
                || ! preg_match('/^[A-Z]-\d{2,}$/', $cols[0]) || ! ctype_digit($cols[3])
                || (count($cols) >= 6 && ! ctype_digit($cols[4]))) {
                $skipped[] = $i + 1;

                continue;
            }
            $rows[$cols[0]] = [
                'created' => $created,
                'closed' => $closed,
                'commits' => (int) $cols[3],
                'codeCommits' => count($cols) >= 6 ? (int) $cols[4] : null,
                'codeHashes' => count($cols) >= 6 && $cols[5] !== '' ? explode(',', $cols[5]) : [],
                'work' => count($cols) >= 7 ? self::parseTrailers($cols[6]) : null,
                // P-495: seconds spent in test runs and how many there were, from the run log. Empty is
                // NOT zero: a card with no run we know of says nothing, a card with zero would be a claim.
                'tested' => count($cols) >= 9 && ctype_digit($cols[7]) && ctype_digit($cols[8])
                    ? ['seconds' => (int) $cols[7], 'runs' => (int) $cols[8]]
                    : null,
            ];
        }

        return new self($rows, $skipped, $builtAt, $builtOn, $unbound, $unboundScanned);
    }

    /**
     * The trailers column: entries `<hash>|<duration as written>|<agent>|<agent>...`
     * joined by `;`, one per code commit. A commit nobody signed has no agents and
     * `duration` null: empty, never 0. Several agents stay several. A duration that is
     * not `[Nh][Nm][Ns]` (at least one part) is null as well, and its text stays in
     * `durationText` so the garbage can be shown rather than hidden or turned into 0.
     *
     * @return list<array{hash: string, agents: list<string>, duration: ?int, durationText: string}>
     */
    public static function parseTrailers(string $field): array
    {
        $out = [];
        foreach (explode(';', $field) as $entry) {
            if (trim($entry) === '') {
                continue;
            }
            $parts = array_map('trim', explode('|', $entry));
            $hash = array_shift($parts);
            $text = (string) array_shift($parts);
            $out[] = [
                'hash' => $hash,
                'agents' => array_values(array_filter($parts, fn (string $a) => $a !== '')),
                'duration' => self::duration($text),
                'durationText' => $text,
            ];
        }

        return $out;
    }

    /** Seconds in `22m11s`, `1h5m`, `45s`; null for anything else, including the empty string. */
    private static function duration(string $text): ?int
    {
        if (! preg_match('/^(?:(\d+)h)?(?:(\d+)m)?(?:(\d+)s)?$/', $text, $m) || $text === '') {
            return null;
        }

        return ((int) ($m[1] ?? 0)) * 3600 + ((int) ($m[2] ?? 0)) * 60 + (int) ($m[3] ?? 0);
    }

    private static function date(string $value): ?DateTimeImmutable
    {
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $d !== false && $d->format('Y-m-d') === $value ? $d : null;
    }
}
