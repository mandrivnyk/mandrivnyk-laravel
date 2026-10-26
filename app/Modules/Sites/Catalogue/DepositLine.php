<?php

namespace App\Modules\Sites\Catalogue;

use App\Modules\Rental\Deposit\DepositRule;

/**
 * P-464 (owner's decision of 25.10): the line of the deposit as production prints it - the whole sum, then
 * for every accepted document "OR document + the share of the sum that stays in money":
 * `Застава: 3700 грн АБО Водійські права + 1850 грн АБО Закордонний паспорт (біометричний) + 1850 грн`.
 *
 * Nothing is invented here: the documents and the percent are the shop's settings
 * ({@see DepositRule}), the share is {@see DepositRule::withDocument()} (the one arithmetic the admin
 * uses too), in whole hryvnias like every storefront number. No deposit (`null` or 0) is no line at all,
 * never "0 грн OR document + 0 грн".
 */
final class DepositLine
{
    // P-492: the documents come back in their SHORT form ({@see DepositNames::allShort()}), because the one
    // text is printed in boxes as narrow as a tile's 249 px, where a full name does not fit. A recorded order
    // in the cabinet keeps its own snapshot and never comes through here.

    /** The money part when a document is left, whole hryvnias; null when there is no deposit. */
    public static function part(?int $total, DepositRule $rule): ?int
    {
        return $total === null || $total <= 0 ? null : (int) round($rule->withDocument((float) $total));
    }

    /**
     * @return ?array{total: int, part: int, documents: list<string>} null when there is no deposit
     */
    public static function of(?int $total, DepositRule $rule): ?array
    {
        $part = self::part($total, $rule);

        return $part === null ? null : ['total' => $total, 'part' => $part, 'documents' => DepositNames::allShort($rule->documents)];
    }
}
