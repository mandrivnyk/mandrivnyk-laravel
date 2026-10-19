<?php

namespace App\Support\Docs;

/**
 * docs/tasks/P-371: the rows of docs/tasks/BACKLOG.md, the remainder that is not a card yet.
 *
 * A row is a data row of a table whose header has a `Блокувальник` column that is not the
 * first one (the table with it first is the legend of the blockers, not work). The section is
 * the last `## ` heading above the row, which is the milestone the row belongs to.
 */
final class BacklogRemainder
{
    public const FILE = 'BACKLOG.md';

    /**
     * @param  list<array{line: int, section: string, item: string, blocker: string, cards: list<string>}>  $rows
     *                                                                                                              `cards` are the card IDs named in the blocker cell, not in the description
     */
    private function __construct(public readonly array $rows) {}

    public static function load(string $dir): ?self
    {
        $path = rtrim($dir, '/').'/'.self::FILE;

        return is_file($path) ? self::parse((string) file_get_contents($path)) : null;
    }

    public static function parse(string $text): self
    {
        $rows = [];
        $section = '';
        $column = null; // blocker column of the table being read; -1 = a table that is not work; null = no table
        $afterHeader = false;

        foreach (preg_split('/\r\n|\n/', $text) as $i => $line) {
            if (preg_match('/^##\s+(.*?)\s*$/', $line, $m)) {
                $section = $m[1];
            }
            if (! str_starts_with(ltrim($line), '|')) {
                $column = null;
                $afterHeader = false;

                continue;
            }
            $cells = array_map('trim', explode('|', trim(trim($line), '|')));
            if ($column === null) {
                $at = array_search('Блокувальник', $cells, true);
                $column = $at !== false && $at > 0 ? $at : -1;
                $afterHeader = true;

                continue;
            }
            if ($afterHeader) {
                $afterHeader = false; // the |---| line

                continue;
            }
            if ($column < 0 || ! isset($cells[$column])) {
                continue;
            }
            preg_match_all(TaskCard::ID_REFERENCE, $cells[$column], $ids);
            $rows[] = [
                'line' => $i + 1,
                'section' => $section,
                'item' => $cells[0],
                'blocker' => $cells[$column],
                'cards' => array_values(array_unique($ids[0])),
            ];
        }

        return new self($rows);
    }

    public function count(): int
    {
        return count($this->rows);
    }

    /** @return array<string, int> section => number of rows, in file order */
    public function bySection(): array
    {
        $by = [];
        foreach ($this->rows as $row) {
            $by[$row['section']] = ($by[$row['section']] ?? 0) + 1;
        }

        return $by;
    }
}
