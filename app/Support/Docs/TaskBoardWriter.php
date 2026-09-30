<?php

namespace App\Support\Docs;

/**
 * `docs:tasks:check --write`: regenerates the board table from the card
 * field blocks. Only the table lines are replaced; every other byte of
 * README.md stays as it was. Row order is the existing table's; cards
 * without a row are appended in file-name order; rows without a card go.
 */
final class TaskBoardWriter
{
    /** The real board is a review action, not an executor's: refuse it. */
    public static function isProtected(string $dir, string $protected): bool
    {
        $a = realpath($dir);
        $b = realpath($protected);

        return $a !== false && $b !== false && $a === $b;
    }

    public function render(TaskCorpus $corpus): ?string
    {
        $board = $corpus->board;
        if ($board === null) {
            return null;
        }

        $byId = $corpus->byId();
        $ordered = [];
        foreach ($board->rows as $row) {
            if (isset($byId[$row['id']])) {
                $ordered[$row['id']] = $byId[$row['id']];
            }
        }
        foreach ($corpus->cards as $card) {
            $ordered[$card->id] ??= $card;
        }

        $table = [$board->lines[$board->first], $board->lines[$board->first + 1] ?? '|---|---|---|---|'];
        foreach ($ordered as $card) {
            $title = str_replace('|', '\|', $card->value('Назва') !== '' ? $card->value('Назва') : $card->id);
            $table[] = "| {$card->id} | [{$title}]({$card->file}) | {$card->executor()} | {$card->status()} |";
        }

        $lines = array_merge(
            array_slice($board->lines, 0, $board->first),
            $table,
            array_slice($board->lines, $board->last + 1),
        );

        return implode("\n", $lines);
    }

    /** @return bool whether a board was found and rewritten */
    public function write(TaskCorpus $corpus): bool
    {
        $text = $this->render($corpus);
        if ($text === null) {
            return false;
        }
        file_put_contents($corpus->dir.'/README.md', $text);

        return true;
    }
}
