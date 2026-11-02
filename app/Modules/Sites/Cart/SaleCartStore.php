<?php

namespace App\Modules\Sites\Cart;

use App\Modules\Orders\Sale\UsedForSale;
use Illuminate\Contracts\Session\Session;

/**
 * P-447: the used pieces the visitor means to buy, in the same session as the rental cart and apart from it:
 * a list of variant ids and nothing else. A purchase has no dates, no quantity (one piece is one piece) and no
 * deposit, so it would only be a line of {@see CartStore} with its fields left empty; a key of its own leaves
 * the rental cart's lines, and everything that reads them, exactly as they were.
 *
 * It holds a wish, not a claim: that nobody else holds the piece is decided when the request is placed, under
 * a lock in the database ({@see UsedForSale}), because two visitors have two carts.
 */
final class SaleCartStore
{
    /** Not under 'prokat.cart.': the session reads dots as nesting, and that would put this list inside the rental cart's array. */
    public const KEY = 'prokat.sale';

    public function __construct(private readonly Session $session) {}

    /** P-603: the same selection the rental cart uses - one set for the whole cart, both of its halves. */
    public function selection(): CartSelection
    {
        return new CartSelection($this->session);
    }

    /** @return list<int> in the order added */
    public function all(): array
    {
        return array_values(array_map('intval', (array) $this->session->get(self::KEY, [])));
    }

    public function add(int $variantId): void
    {
        $ids = $this->all();
        if (! in_array($variantId, $ids, true)) {
            $ids[] = $variantId;
            $this->session->put(self::KEY, $ids);
        }
    }

    public function remove(int $variantId): void
    {
        $this->session->put(self::KEY, array_values(array_filter($this->all(), fn (int $id) => $id !== $variantId)));
    }

    public function clear(): void
    {
        $this->session->forget(self::KEY);
    }
}
