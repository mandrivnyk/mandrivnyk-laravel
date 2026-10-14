<?php

namespace App\Access\Journal;

use Illuminate\Database\Eloquent\Model;

/**
 * P-280: what a journal says about itself to the screen of journals. The screen READS journals; it
 * never writes one, and it does not know the columns of any of them. Two of the seven have no `note`
 * (the catalogue's and the client's keep field, label and values and compose the sentence in the
 * model), so the screen cannot read a `note` column: it asks each journal for its entries
 * ({@see entries()}) and for the few facts a filter needs. A journal joins the screen by being added to
 * {@see JournalRegistry}; nothing else changes.
 *
 * Every journal table must have `id`, `actor_id` and `occurred_at`; that much is the same in all seven.
 */
interface JournalSource
{
    /** The key of the tab and of the row (`orders`); stable, it goes in the address. */
    public function key(): string;

    /** The words on the tab. */
    public function tab(): string;

    /** @return class-string<Model> the journal's model; its table is the journal's table */
    public function model(): string;

    /**
     * SQL over the journal's own columns that is true for a row carried in from legacy, or null when
     * the journal has no such rows. Such rows are hidden until the screen is asked to show them.
     */
    public function importedCondition(): ?string;

    /** The column that holds the kind of an event, or null when the journal has no kinds to filter by. */
    public function kindColumn(): ?string;

    /** @return array<string, string> kind code => the words for it */
    public function kinds(): array;

    /** @return list<string> the columns a search looks in, besides the kind's words */
    public function searchColumns(): array;

    /**
     * The entries for these rows, loaded with their actor and subject in a constant number of queries.
     *
     * @param  list<int>  $ids
     * @return array<int, JournalEntry> by id of the row
     */
    public function entries(array $ids): array;
}
