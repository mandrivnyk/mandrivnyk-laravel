<?php

namespace App\Modules\Sites\Cart;

use App\Modules\Orders\Sale\UsedForSale;
use Illuminate\Contracts\Session\Session;

/**
 * P-447: the pieces the visitor means to buy, in the same session as the rental cart and apart from it. A purchase
 * has no dates and no deposit, so it would only be a line of {@see CartStore} with its fields left empty; a key of
 * its own leaves the rental cart's lines, and everything that reads them, exactly as they were.
 *
 * It holds a wish, not a claim: that nobody else holds the piece is decided when the request is placed, under a lock
 * in the database ({@see UsedForSale} and its counterpart for new goods), because two visitors have two carts.
 *
 * The counterpart is NOT named with a `@see` here on purpose: Pint turns one into a `use`, and `CartTest` reads
 * these files to say that the cart never reaches for the park or the stock (ADR 0010). An import added by a
 * formatter is exactly the kind of reach that guard is there to catch.
 *
 * P-614: it now carries a QUANTITY as well, and only because the two halves of the purchase are two different things.
 * A used piece is one object in a shed - there is one of it, and «two» is meaningless. A new one is stock: the shop
 * has a number of them, and a visitor may want three. So the session holds a map of variant id to quantity, the
 * quantity of a used piece is always 1, and nothing here knows which is which - that is the caller's to say, because
 * the condition lives on the variant and this class never reads the database.
 *
 * The shape on disk changed, and a session written before this card is a plain list. It is read as «one of each»
 * rather than thrown away: a visitor mid-purchase would otherwise find the cart empty for no reason they could see.
 */
final class SaleCartStore
{
    /** Not under 'prokat.cart.': the session reads dots as nesting, and that would put this inside the rental cart's array. */
    public const KEY = 'prokat.sale';

    public function __construct(private readonly Session $session) {}

    /** P-603: the same selection the rental cart uses - one set for the whole cart, both of its halves. */
    public function selection(): CartSelection
    {
        return new CartSelection($this->session);
    }

    /** @return list<int> the variant ids, in the order added */
    public function all(): array
    {
        return array_keys($this->map());
    }

    /** @return array<int, int> variant id => quantity, in the order added */
    public function quantities(): array
    {
        return $this->map();
    }

    public function quantityOf(int $variantId): int
    {
        return $this->map()[$variantId] ?? 0;
    }

    /** One more of this variant, never past the limit the caller read from the stock. */
    public function add(int $variantId, int $limit = 1): void
    {
        $this->setQuantity($variantId, min(max(1, $limit), $this->quantityOf($variantId) + 1));
    }

    /** A quantity the caller has already measured against the stock; below one the line goes. */
    public function setQuantity(int $variantId, int $quantity): void
    {
        $map = $this->map();
        if ($quantity < 1) {
            unset($map[$variantId]);
        } else {
            $map[$variantId] = $quantity;
        }
        $this->session->put(self::KEY, $map);
    }

    public function remove(int $variantId): void
    {
        $this->setQuantity($variantId, 0);
    }

    public function clear(): void
    {
        $this->session->forget(self::KEY);
    }

    /**
     * What is in the session, as a map, whichever of the two shapes it was written in.
     *
     * @return array<int, int>
     */
    private function map(): array
    {
        $kept = (array) $this->session->get(self::KEY, []);
        $isMap = $this->looksLikeAMap($kept);
        $map = [];
        foreach ($kept as $key => $value) {
            $id = (int) ($isMap ? $key : $value);
            if ($id > 0) {
                $map[$id] = $isMap ? max(1, (int) $value) : 1;
            }
        }

        return $map;
    }

    /**
     * A map has the variant id for a key; the old list has 0, 1, 2…
     *
     * A single-piece cart is the one case where the two shapes could be told apart wrongly - `[0 => 17]` is a list
     * and `[17 => 1]` is a map - so the question is asked of the KEYS, which are positions in one and ids in the
     * other, and never of the values.
     *
     * @param  array<array-key, mixed>  $kept
     */
    private function looksLikeAMap(array $kept): bool
    {
        return $kept !== [] && array_keys($kept) !== range(0, count($kept) - 1);
    }
}
