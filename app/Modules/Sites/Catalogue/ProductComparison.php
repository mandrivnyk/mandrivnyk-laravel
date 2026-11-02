<?php

namespace App\Modules\Sites\Catalogue;

use App\Modules\Rental\Models\CatalogueProduct;
use Illuminate\Support\Collection;

/**
 * P-592: the products of the guest list «Порівняння», side by side.
 *
 * Nothing about a product is worked out here. The columns are the catalogue's own cards ({@see ProductCards}), and
 * the rows are the characteristics the PRODUCT PAGE prints ({@see ProductPage::attributes()}) - the same source, so
 * the table and the page cannot disagree about what a thing is.
 *
 * `same` is legacy's own rule (`shopFrontendCompare.action.php`): a row counts as the same only when every product
 * has that characteristic AND every value is equal. A product that simply lacks it makes the row different, because
 * «it has none» is a difference and hiding it would hide the answer.
 *
 * Two departures from legacy, both named.
 *  - **A cell is the row's texts joined, without the «(тільки варіант: …)» note** the product page adds. A
 *    comparison cell has one line's room; the note belongs where there is room to read it.
 *  - **A maximum of columns, which legacy has NOT got.** Its action takes whatever the cookie holds, so twenty
 *    marked things would print a twenty-column table. {@see self::COLUMNS} is ours and the arithmetic is the frame:
 *    1170 px of content less ~200 for the names of the rows leaves ~970, and a column of a name, a picture and
 *    three rates needs ~190 - so five. The rest of the list is kept, not dropped: the page compares the newest
 *    five and says that it did.
 */
final class ProductComparison
{
    /** How many things can stand side by side. Ours, not legacy's - see the class note. */
    public const COLUMNS = 5;

    /** Fewer than this is nothing to compare. */
    public const LEAST = 2;

    /**
     * @param  Collection<int, int>  $ids  the ids of the list, newest first
     * @return array{products: list<array<string, mixed>>, rows: list<array{name: string, cells: list<?string>, same: bool}>, shown: int}
     */
    public static function of(Collection $ids, string $locale): array
    {
        $loaded = $ids->isEmpty() ? new Collection : ProductCards::load($ids);
        $standing = $ids
            ->filter(fn (int $id) => ($loaded[$id] ?? null) instanceof CatalogueProduct && $loaded[$id]->is_published)
            ->take(self::COLUMNS)
            ->values();

        if ($standing->count() < self::LEAST) {
            return ['products' => [], 'rows' => [], 'shown' => $standing->count()];
        }

        $cards = ProductCards::of($standing, $locale, $loaded);

        $columns = [];
        foreach ($standing as $id) {
            $columns[] = self::characteristicsOf($loaded[$id], $locale);
        }

        // The order of the rows is the first product's, and a name only the later ones have is appended - as
        // legacy's loop over `$p->features` builds it.
        $names = [];
        foreach ($columns as $column) {
            foreach (array_keys($column) as $name) {
                $names[$name] = true;
            }
        }

        $rows = [];
        foreach (array_keys($names) as $name) {
            $cells = array_map(fn (array $column) => $column[$name] ?? null, $columns);
            $rows[] = [
                'name' => $name,
                'cells' => array_values($cells),
                'same' => ! in_array(null, $cells, true) && count(array_unique($cells)) === 1,
            ];
        }

        return [
            'products' => $cards,
            // P-596 (owner, 02.11): the rates stand FIRST and as rows of the same table, so one day of two things
            // is read across one line. They used to sit in each column's head, where comparing them meant looking
            // up and down. They obey «лише різні» by being ordinary rows - nothing in the switch knows about them.
            'rows' => [...self::rateRows($cards), ...$rows],
            'shown' => $standing->count(),
        ];
    }

    /**
     * The rental rates as rows - one per day the card shows, a cell per thing.
     *
     * The numbers are the CARD's own ({@see CardPrices::SHOWN_DAYS} through {@see ProductCards}), not a second
     * reading: a row of this table can therefore never show a sum the tile of the same thing does not.
     *
     * @param  list<array<string, mixed>>  $cards
     * @return list<array{name: string, cells: list<?string>, same: bool}>
     */
    private static function rateRows(array $cards): array
    {
        $currency = __('sites.category.currency');
        $rows = [];

        foreach (CardPrices::SHOWN_DAYS as $day) {
            $cells = array_map(function (array $card) use ($day, $currency): ?string {
                $rate = $card['prices']['shown'][$day] ?? null;

                return $rate === null ? null : number_format($rate, 0, '', ' ').' '.$currency;
            }, $cards);

            // A day nobody has a rate for is not a row: an empty line across the table says nothing.
            if (array_filter($cells) === []) {
                continue;
            }

            $rows[] = [
                // The label is the card's own, star and all - day 2 is the weekend pair (P-474).
                'name' => trans_choice('sites.card.days', $day, ['count' => $day.($day === 2 ? '*' : '')]),
                'cells' => array_values($cells),
                'same' => ! in_array(null, $cells, true) && count(array_unique($cells)) === 1,
            ];
        }

        return $rows;
    }

    /**
     * One product's characteristics as a map of name => text, from the very rows its page prints.
     *
     * @return array<string, string>
     */
    private static function characteristicsOf(CatalogueProduct $product, string $locale): array
    {
        $of = [];
        foreach ((new ProductPage($product, $locale))->attributes()['rows'] as $row) {
            $texts = array_values(array_filter(array_map(
                fn (array $entry) => trim((string) $entry['text']),
                $row['entries'],
            ), fn (string $text) => $text !== ''));

            if ($texts !== []) {
                $of[$row['name']] = implode(', ', array_unique($texts));
            }
        }

        return $of;
    }
}
