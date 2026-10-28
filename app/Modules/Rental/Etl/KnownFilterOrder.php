<?php

namespace App\Modules\Rental\Etl;

use App\Modules\Sites\Parity\KnownAddressGaps;

/**
 * P-460 (the owner's decision of 25.10, looking at the tents filter): "swap the blocks «Кількість місць» and
 * «Кількість входів»". The order of a category's filter groups is DATA - `catalogue_category_filter.sort`, one
 * row per category - and it is imported from the legacy's own `filter` string, so a plain UPDATE would be undone
 * by the next import and would redden {@see CategoryFieldsReconciler}, which checks that very order against the
 * legacy.
 *
 * So the divergence is NAMED here, the way {@see KnownAddressGaps} names the ones in the
 * address parity: the importer applies these swaps after it syncs, and the reconciler compares the legacy's order
 * with the same swaps applied. The reconciliation stays true and green - green because it knows, not because it
 * stopped looking - and a reader sees in one place what we changed on purpose and why.
 */
final class KnownFilterOrder
{
    /** The day the list was measured on the live dev catalogue: every row below is true as of it. */
    public const MEASURED = '2026-10-27';

    /**
     * Category legacy_id => pairs of characteristic legacy_ids whose positions are exchanged.
     *
     * 40 is `prokat-arenda-palatok-kiev`, the one on the owner's screenshot (measured 2026-10-27: nine groups,
     * 94 `vmestitelnost_chelovek` at 2 and 96 `kolichestvo_vkhodov` at 3). Its subcategories - the 3-person and
     * 4-person ones - carry no «Кількість місць» group at all, and rightly: there every product holds the same
     * number, so there is nothing to swap and nothing to name.
     *
     * @return array<int, list<array{0: int, 1: int}>>
     */
    public static function swaps(): array
    {
        return [
            40 => [[94, 96]],
        ];
    }

    /**
     * The same order with the swaps applied, for whoever compares ours with the legacy's.
     *
     * @param  list<int>  $legacyOrder  characteristic legacy_ids in the legacy's own order
     * @return list<int>
     */
    public static function applied(int $categoryLegacyId, array $legacyOrder): array
    {
        foreach (self::swaps()[$categoryLegacyId] ?? [] as [$one, $other]) {
            $first = array_search($one, $legacyOrder, true);
            $second = array_search($other, $legacyOrder, true);
            if ($first === false || $second === false) {
                // The pair is not in this category's list: nothing to swap, and nothing is invented.
                continue;
            }
            [$legacyOrder[$first], $legacyOrder[$second]] = [$legacyOrder[$second], $legacyOrder[$first]];
        }

        return array_values($legacyOrder);
    }
}
