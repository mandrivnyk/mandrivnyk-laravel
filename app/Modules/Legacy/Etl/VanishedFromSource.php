<?php

namespace App\Modules\Legacy\Etl;

/**
 * P-331: the one rule for every import, written once so the next import does not choose again.
 *
 *   RULE: when a row is gone from the source, an import never stays silent and never guesses:
 *   it names the row by legacy_id and ends the run red; it removes only a copy of the source
 *   that nothing refers to and nothing was spent on, and only on the owner's word where a
 *   buyer can see the change; anything that holds money or history (orders, items, bookings,
 *   order events, client links) it leaves untouched and names, until the owner decides.
 *
 * Why this and not "always remove" or "always keep":
 *  - "always remove" is how tags, feature values, collections, pages and the blog already behave,
 *    and it is right for them: they are a mirror of the source, nothing was spent on them. It is
 *    wrong for an order: the source says `deleted`, our row is a fact that a person was served
 *    and paid; losing it silently loses money and history (P-331, 3 orders, 14 940 UAH).
 *  - "always keep" is how variants and orders behaved, and it hides the drift: the count in the
 *    reconciliation moved, but nobody was told which rows or why.
 *  - There is no soft-delete column on variants or orders and this card does not invent one, so
 *    "mark" means: say it, by id, every run, until the owner's decision turns the number to 0.
 *
 * Nothing here removes anything. It only turns two lists of keys into a difference and a line
 * of text, so every importer and every reconciliation says it in the same words.
 */
final class VanishedFromSource
{
    /**
     * @param  iterable<int|string>  $ours  legacy_id of every row of ours that carries one
     * @param  iterable<int|string>  $seen  legacy_id of every row the source still gives
     * @return list<int> sorted, ours but not in the source
     */
    public static function ids(iterable $ours, iterable $seen): array
    {
        $seenSet = [];
        foreach ($seen as $id) {
            $seenSet[(int) $id] = true;
        }

        $gone = [];
        foreach ($ours as $id) {
            if (! isset($seenSet[(int) $id])) {
                $gone[(int) $id] = true;
            }
        }

        $ids = array_keys($gone);
        sort($ids);

        return $ids;
    }

    /**
     * One printable line: what, how many, which. Ids only: no name, phone, address or comment.
     *
     * @param  list<int>  $ids
     */
    public static function line(string $what, array $ids): string
    {
        return sprintf('%s: %d, legacy_id: %s', $what, count($ids), $ids === [] ? '-' : implode(', ', $ids));
    }
}
