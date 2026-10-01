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
 * The PHP side never calls git: it only reads this file.
 */
final class TaskDates
{
    /**
     * @param  array<string, array{created: DateTimeImmutable, closed: ?DateTimeImmutable, commits: int, codeCommits: ?int, codeHashes: list<string>}>  $rows  by card ID
     * @param  list<int>  $skippedLines  line numbers that are not a well-formed row
     */
    public function __construct(public readonly array $rows, public readonly array $skippedLines) {}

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
        foreach (preg_split('/\r\n|\n/', (string) file_get_contents($path)) as $i => $line) {
            if (trim($line) === '') {
                continue;
            }
            $cols = explode("\t", $line);
            $shaped = in_array(count($cols), [4, 6], true);
            $created = $shaped ? self::date($cols[1]) : null;
            $closed = $shaped && $cols[2] !== '' ? self::date($cols[2]) : null;
            if ($created === null || ($cols[2] !== '' && $closed === null)
                || ! preg_match('/^[A-Z]-\d\d$/', $cols[0]) || ! ctype_digit($cols[3])
                || (count($cols) === 6 && ! ctype_digit($cols[4]))) {
                $skipped[] = $i + 1;

                continue;
            }
            $rows[$cols[0]] = [
                'created' => $created,
                'closed' => $closed,
                'commits' => (int) $cols[3],
                'codeCommits' => count($cols) === 6 ? (int) $cols[4] : null,
                'codeHashes' => count($cols) === 6 && $cols[5] !== '' ? explode(',', $cols[5]) : [],
            ];
        }

        return new self($rows, $skipped);
    }

    private static function date(string $value): ?DateTimeImmutable
    {
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $d !== false && $d->format('Y-m-d') === $value ? $d : null;
    }
}
