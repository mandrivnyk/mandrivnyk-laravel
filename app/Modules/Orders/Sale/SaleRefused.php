<?php

namespace App\Modules\Orders\Sale;

use InvalidArgumentException;

/**
 * P-447: a used piece the order cannot hold. Two causes, both named: somebody else's request already holds it
 * ({@see UsedForSale::held()}), or it is no longer for sale (no used variant with a price, any more).
 * Thrown inside the order's transaction, so nothing of the order is left behind.
 */
final class SaleRefused extends InvalidArgumentException
{
    /** P-483: true when the refused thing was a NEW variant - the cart says a different sentence for it than for a used piece. */
    public function __construct(string $message, public readonly int $variantId, public readonly bool $isNewGoods = false)
    {
        parent::__construct($message);
    }

    public static function taken(int $variantId): self
    {
        return new self("Б/у позицію (варіант {$variantId}) уже тримає інша заявка: двом покупцям її не продати.", $variantId);
    }

    public static function notForSale(int $variantId): self
    {
        return new self("Варіант {$variantId} не продається як б/у: його немає, він недоступний, це не б/у або в нього немає ціни.", $variantId);
    }

    /** P-483: a new variant of which the orders have already taken everything that was declared. */
    public static function soldOut(int $variantId): self
    {
        return new self("Нового товару (варіант {$variantId}) не лишилось: усе вже тримають інші заявки.", $variantId, true);
    }

    /** P-483: a variant that is not on offer as NEW (not new, unavailable, no price, or no stock to offer). */
    public static function notNewForSale(int $variantId): self
    {
        return new self("Варіант {$variantId} не продається як новий: його немає, він недоступний, це не новий, немає ціни або залишку.", $variantId, true);
    }
}
