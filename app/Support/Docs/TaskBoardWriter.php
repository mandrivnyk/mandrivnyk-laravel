<?php

namespace App\Support\Docs;

/**
 * `docs:tasks:check --write`: regenerates the board table from the card
 * field blocks. Only the table lines are replaced; every other byte of
 * README.md stays as it was. Row order is the existing table's; cards
 * without a row are appended in file-name order; rows without a card go.
 *
 * P-505, ADR 0038: one exception to "only the table lines". A card red under
 * rule 23 - it claims a status its own history does not explain - no longer
 * stops the whole publication; its row carries a MARK beside the status, and
 * a note above the table counts such rows. The note is written only while
 * there are any, and the pair this writer left last time (the note and the
 * blank line under it) is taken off first, so nothing accumulates. The status
 * is printed as the card writes it: the mark stands beside it, not instead of
 * it, and {@see TaskBoard::withoutMark()} cuts it back off on the way in.
 */
final class TaskBoardWriter
{
    /** The mark a disputed row carries after its status; the rule number follows it. */
    public const DISPUTED_MARK = '⚠ правило';

    /** The note above the table. Its prefix is how the previous run's note is recognised. */
    private const NOTE_PREFIX = '**Спірних рядків:';

    /** The real board is a review action, not an executor's: refuse it. */
    public static function isProtected(string $dir, string $protected): bool
    {
        $a = realpath($dir);
        $b = realpath($protected);

        return $a !== false && $b !== false && $a === $b;
    }

    /**
     * @param  array<string, string>  $disputed  card id => the rule number its row is marked with (P-505)
     */
    public function render(TaskCorpus $corpus, array $disputed = []): ?string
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
        $marked = 0;
        foreach ($ordered as $card) {
            $title = str_replace('|', '\|', $card->label() !== '' ? $card->label() : $card->id);
            $status = $card->status();
            if (isset($disputed[$card->id])) {
                $status .= ' '.self::DISPUTED_MARK.' '.$disputed[$card->id];
                $marked++;
            }
            $table[] = "| {$card->id} | [{$title}]({$card->file}) | {$card->executor()} | {$status} |";
        }

        $lines = array_merge(
            self::above(array_slice($board->lines, 0, $board->first), $marked, $disputed),
            $table,
            array_slice($board->lines, $board->last + 1),
        );

        return implode("\n", $lines);
    }

    /**
     * P-505: what stands above the table - the previous note taken off, the current one put on.
     * Zero is not printed: a line that says "0" is a line people learn to skip.
     *
     * @param  list<string>  $above
     * @param  array<string, string>  $disputed
     * @return list<string>
     */
    private static function above(array $above, int $marked, array $disputed): array
    {
        $n = count($above);
        if ($n >= 2 && str_starts_with(ltrim($above[$n - 2]), self::NOTE_PREFIX) && trim($above[$n - 1]) === '') {
            $above = array_slice($above, 0, $n - 2);
        }
        if ($marked === 0) {
            return $above;
        }
        $rules = implode(', ', array_values(array_unique($disputed)));
        $above[] = self::NOTE_PREFIX.' '.$marked.'** — ці картки заявляють статус, якого їх історія не підтверджує (правило '.$rules.'); статус показаний як є, позначка стоїть поряд — і доки вона там, `docs:tasks:check` вертає 1.';
        $above[] = '';

        return $above;
    }

    /**
     * @param  array<string, string>  $disputed  card id => rule number (P-505)
     * @return bool whether a board was found and rewritten
     */
    public function write(TaskCorpus $corpus, array $disputed = []): bool
    {
        $text = $this->render($corpus, $disputed);
        if ($text === null) {
            return false;
        }
        file_put_contents($corpus->dir.'/README.md', $text);

        return true;
    }
}
