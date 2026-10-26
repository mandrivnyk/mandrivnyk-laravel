<?php

namespace App\Support\Docs;

/**
 * The table in README.md. `first`/`last` are 0-based indexes into `lines`
 * of the header row and the last row, so the writer can replace the table
 * and leave every other byte of the file alone.
 *
 * @phpstan-type Row array{id: string, link: ?string, title: string, line: int, status: string, executor: string, cells: int}
 */
final class TaskBoard
{
    /**
     * @param  list<string>  $lines  the raw file split on "\n"
     * @param  list<array{id: string, link: ?string, title: string, line: int, status: string, executor: string, cells: int}>  $rows
     */
    public function __construct(
        public readonly string $path,
        public readonly array $lines,
        public readonly int $first,
        public readonly int $last,
        public readonly array $rows,
    ) {}

    public static function parse(string $displayPath, string $text): ?self
    {
        $lines = explode("\n", $text);
        $first = null;

        foreach ($lines as $i => $line) {
            if (preg_match('/^\|\s*ID\s*\|/u', $line)) {
                $first = $i;
                break;
            }
        }

        if ($first === null) {
            return null;
        }

        $last = $first;
        $rows = [];

        for ($i = $first + 1; $i < count($lines) && str_starts_with(ltrim($lines[$i]), '|'); $i++) {
            $last = $i;
            if ($i === $first + 1) {
                continue; // the |---|---| separator
            }

            $cells = array_map('trim', preg_split('/(?<!\\\\)\|/', trim(rtrim($lines[$i]), '|')));
            $link = preg_match('/\]\(([^)]+)\)/', $cells[1] ?? '', $m) ? $m[1] : null;
            $title = preg_match('/^\[(.*)\]\([^)]*\)$/u', $cells[1] ?? '', $t) ? str_replace('\\|', '|', $t[1]) : ($cells[1] ?? '');

            $rows[] = [
                'id' => $cells[0],
                'link' => $link,
                'title' => $title,
                'line' => $i + 1,
                'executor' => $cells[2] ?? '',
                // P-505: the board may carry a mark beside a disputed status (TaskBoardWriter::DISPUTED_MARK).
                // It is presentation, so it is cut here once and no rule - 4 above all - ever sees it.
                'status' => self::withoutMark($cells[3] ?? ''),
                'cells' => count($cells),
            ];
        }

        return new self($displayPath, $lines, $first, $last, $rows);
    }

    /** P-505: the status as the card writes it, without the board's own mark about rule 23. */
    public static function withoutMark(string $cell): string
    {
        return trim(preg_replace('/\s*'.preg_quote(TaskBoardWriter::DISPUTED_MARK, '/').'\s*\d*\s*$/u', '', $cell) ?? $cell);
    }
}
