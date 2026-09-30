<?php

namespace App\Support\Docs;

use DateTimeImmutable;
use RuntimeException;

/**
 * The TSV built on the host by `tools/task-dates.sh`:
 * `<ID> <first commit date> <first "Статус: done" date, or empty> <commit count>`.
 * The PHP side never calls git: it only reads this file.
 */
final class TaskDates
{
    /**
     * @param  array<string, array{created: DateTimeImmutable, closed: ?DateTimeImmutable, commits: int}>  $rows  by card ID
     * @param  list<int>  $skippedLines  line numbers that are not a well-formed row
     */
    public function __construct(public readonly array $rows, public readonly array $skippedLines) {}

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
            $created = count($cols) === 4 ? self::date($cols[1]) : null;
            $closed = count($cols) === 4 && $cols[2] !== '' ? self::date($cols[2]) : null;
            if ($created === null || ($cols[2] !== '' && $closed === null)
                || ! preg_match('/^[A-Z]-\d\d$/', $cols[0]) || ! ctype_digit($cols[3])) {
                $skipped[] = $i + 1;

                continue;
            }
            $rows[$cols[0]] = ['created' => $created, 'closed' => $closed, 'commits' => (int) $cols[3]];
        }

        return new self($rows, $skipped);
    }

    private static function date(string $value): ?DateTimeImmutable
    {
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $d !== false && $d->format('Y-m-d') === $value ? $d : null;
    }
}
