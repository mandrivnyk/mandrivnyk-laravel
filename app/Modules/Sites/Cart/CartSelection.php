<?php

namespace App\Modules\Sites\Cart;

use Illuminate\Contracts\Session\Session;

/**
 * P-603: which lines of the cart the next request takes, and which wait for the one after.
 *
 * What is kept is the UNTICKED set, not the ticked one, and that is the whole design: a cart from
 * before this card, a line added a second ago, a piece the visitor has not looked at - all of them are
 * ticked, because they are not in here. A ticked set would have to be written on every add, by every
 * path that touches the cart, and a path that forgot would quietly drop a line out of the order.
 *
 * It lives in the same session as the cart itself ({@see CartStore}), so it belongs to the guest, needs
 * no row and goes when the cart goes. Nothing here knows what a line costs or whether the gear is free
 * (ADR 0010): it is a set of ids and nothing else.
 */
final class CartSelection
{
    /**
     * `prokat.cart_unticked`, and the underscore is the point: a session key is read with DOT notation, so
     * `prokat.cart.unticked` would have written this set INSIDE the cart, as one more line of it - which is
     * exactly what happened on the first run of P-603's own test («Undefined array key "product"»).
     */
    public const KEY = 'prokat.cart_unticked';

    public function __construct(private readonly Session $session) {}

    public function isTicked(string $id): bool
    {
        return ! in_array($id, $this->untickedLines(), true);
    }

    public function isPieceTicked(int $variantId): bool
    {
        return ! in_array($variantId, $this->untickedPieces(), true);
    }

    /**
     * What the visitor left ticked, said as what they unticked. Both sets are given whole, because a
     * checkbox that is not ticked sends nothing at all: the request says what IS on, so what is off can
     * only be read against the list of everything there is.
     *
     * @param  list<string>  $tickedLines
     * @param  list<string>  $allLines
     * @param  list<int>  $tickedPieces
     * @param  list<int>  $allPieces
     */
    public function keep(array $tickedLines, array $allLines, array $tickedPieces, array $allPieces): void
    {
        $this->session->put(self::KEY, [
            'lines' => array_values(array_diff($allLines, $tickedLines)),
            'pieces' => array_values(array_diff($allPieces, $tickedPieces)),
        ]);
    }

    /**
     * P-627: one row goes back UNTICKED - a line put back by «Повернути» is the line that was taken out,
     * tick and all, and a row the visitor had unticked before removing it must not come back ticked.
     */
    public function untick(string $id): void
    {
        $stored = $this->stored();
        $lines = $this->untickedLines();
        if (! in_array($id, $lines, true)) {
            $lines[] = $id;
        }
        $stored['lines'] = $lines;
        $this->session->put(self::KEY, $stored);
    }

    public function untickPiece(int $variantId): void
    {
        $stored = $this->stored();
        $pieces = $this->untickedPieces();
        if (! in_array($variantId, $pieces, true)) {
            $pieces[] = $variantId;
        }
        $stored['pieces'] = $pieces;
        $this->session->put(self::KEY, $stored);
    }

    /** Everything is taken again: the state after an order, and what a cart with nothing in it means. */
    public function clear(): void
    {
        $this->session->forget(self::KEY);
    }

    /** @return list<string> */
    private function untickedLines(): array
    {
        return array_values(array_map('strval', (array) ($this->stored()['lines'] ?? [])));
    }

    /** @return list<int> */
    private function untickedPieces(): array
    {
        return array_values(array_map('intval', (array) ($this->stored()['pieces'] ?? [])));
    }

    /** @return array<string, mixed> */
    private function stored(): array
    {
        return (array) $this->session->get(self::KEY, []);
    }
}
