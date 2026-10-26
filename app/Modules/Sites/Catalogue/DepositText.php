<?php

namespace App\Modules\Sites\Catalogue;

use App\Modules\Rental\Models\RentalShopSetting;

/**
 * P-492 (owner's words, 26.10): "the deposit must be built and printed by ONE code, and it must be the
 * same in every place". {@see DepositLine} already held the one arithmetic (P-464); this holds the one
 * TEXT, and the storefront component {@see resources/views/components/storefront/deposit.blade.php} is
 * the only thing that prints it.
 *
 * Before this there were eight spellings of the same sentence and five language keys for the same word:
 * three lines with "- " on a list, one flowing line on a product page, a string glued in JavaScript, and
 * five bare sums with their own `number_format`. The parts are the shop's own: the documents from
 * {@see DepositNames} (P-471), the share from {@see DepositLine} - never a second calculation.
 *
 * The parts are returned WHOLE, each one unbreakable ("АБО закорд. паспорт (біом.) + 2 950 грн"): where
 * the box is narrow a part moves to its own line, and it never tears in the middle of a document's name.
 */
final class DepositText
{
    /** The one money format of a deposit: whole hryvnias, a thin group separator, the currency word. */
    public static function money(int|float $sum): string
    {
        return number_format((float) $sum, 0, '', ' ').' '.__('sites.category.currency');
    }

    /**
     * The sum and the "OR document + share" parts, ready to print. Null when there is no deposit at
     * all (P-478: a thing that is sold has none), never "0 грн" and never "+ 0 грн".
     *
     * A part is returned both as the finished words (`text`, which the browser prints as it is) and in its
     * pieces, because the one thing that must never break is the DOCUMENT NAME: measured 26.10 in Chrome, the
     * longest part is 250 px and a tile's box is 249, so a part that refused to break at all would stick out.
     * It breaks after the name instead, and "закорд. паспорт (біом.)" stays whole.
     *
     * @param  ?array{total: int, part: int, documents: list<string>}  $line  from DepositLine::of()
     * @return ?array{sum: string, parts: list<array{text: string, or: string, name: string, money: string}>}
     */
    public static function of(?array $line): ?array
    {
        if ($line === null) {
            return null;
        }

        $or = __('sites.deposit.or');
        $money = self::money($line['part']);
        $parts = $line['part'] > 0
            ? array_map(fn (string $document): array => [
                'text' => $or.' '.$document.' + '.$money,
                'or' => $or,
                'name' => $document,
                'money' => $money,
            ], $line['documents'])
            : [];

        return ['sum' => self::money($line['total']), 'parts' => array_values($parts)];
    }

    /**
     * The same from a bare sum, with the shop's CURRENT rule - which is what every storefront surface
     * wants, because it shows what the shop asks today. A recorded order is the exception and passes
     * its own line (it kept the percent it was taken under), so the rule is read here and nowhere else.
     *
     * @return ?array{sum: string, parts: list<array{text: string, or: string, name: string, money: string}>}
     */
    public static function forSum(int|float|null $total): ?array
    {
        if ($total === null || (float) $total <= 0) {
            return null;
        }

        return self::of(DepositLine::of((int) round((float) $total), RentalShopSetting::current()->depositRule()));
    }
}
