<?php

namespace App\Modules\Rental\Deposit;

use App\Modules\Rental\Enums\VariantCondition;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Pricing\DepositResolver;

/**
 * docs/tasks/P-149-deposit-rules.md: the deposit of ONE unit of a product, and
 * where the number came from. Ported from `shopProkatProductPolicy::depositPrice()`:
 *
 *   own deposit of the product, else the price of the used variant (the lowest
 *   one above zero, as `usedPriceFromSkus` takes the minimum), else the
 *   product's price.
 *
 * Differences, all deliberate:
 *  - an own deposit of `0` is a real zero, `null` inherits (ADR 0014, deviation 2,
 *    which is {@see DepositResolver});
 *  - "the product's price" of legacy is the first `new` variant that has a price
 *    (ADR 0023 reads the same variant for the product's price), and the source
 *    says so, so the manager is told what was taken instead;
 *  - nothing priced at all is {@see self::SOURCE_NONE} with a `null` amount:
 *    unknown, never 0 (rental-schema.md, P-58). Legacy would write 0 there.
 * The base (used or new first) comes from the rule's settings.
 */
final class ProductDeposit
{
    public const SOURCE_OWN = 'own';

    public const SOURCE_USED = 'used';

    public const SOURCE_NEW = 'new';

    public const SOURCE_NONE = 'none';

    private function __construct(
        public readonly ?float $unit,
        public readonly string $source,
        public readonly bool $fellBack,
    ) {}

    public static function for(CatalogueProduct $product, DepositRule $rule): self
    {
        if ($product->deposit_amount !== null) {
            return new self((new DepositResolver)->resolve((float) $product->deposit_amount, 0.0), self::SOURCE_OWN, false);
        }

        $used = self::price($product, VariantCondition::Used, lowest: true);
        $new = self::price($product, VariantCondition::New, lowest: false);

        [$first, $firstSource, $second, $secondSource] = $rule->base === DepositRule::BASE_NEW
            ? [$new, self::SOURCE_NEW, $used, self::SOURCE_USED]
            : [$used, self::SOURCE_USED, $new, self::SOURCE_NEW];

        if ($first !== null) {
            return new self((new DepositResolver)->resolve(null, $first), $firstSource, false);
        }
        if ($second !== null) {
            return new self((new DepositResolver)->resolve(null, $second), $secondSource, true);
        }

        return new self(null, self::SOURCE_NONE, false);
    }

    /** The deposit of `$quantity` units, or null when the unit is unknown. */
    public function forQuantity(int $quantity): ?float
    {
        return $this->unit === null ? null : round($this->unit * $quantity, 2);
    }

    /** What the manager reads under the line; null when the rule was followed plainly. */
    public function note(DepositRule $rule): ?string
    {
        return match (true) {
            $this->source === self::SOURCE_NONE => 'Застава не розрахована: у товару немає варіанта з ціною. Сума лишиться невідомою.',
            $this->source === self::SOURCE_OWN => 'Застава товару задана на самому товарі.',
            $this->fellBack => $rule->base === DepositRule::BASE_NEW
                ? 'Нового варіанта з ціною немає: застава береться від ціни б/в-варіанта.'
                : 'Б/в-варіанта з ціною немає: застава береться від ціни нового варіанта.',
            default => null,
        };
    }

    private static function price(CatalogueProduct $product, VariantCondition $condition, bool $lowest): ?float
    {
        $prices = $product->variants
            ->filter(fn (CatalogueProductVariant $v): bool => $v->condition === $condition && $v->price !== null && (float) $v->price > 0)
            ->map(fn (CatalogueProductVariant $v): float => (float) $v->price);

        if ($prices->isEmpty()) {
            return null;
        }

        return $lowest ? $prices->min() : $prices->first();
    }
}
