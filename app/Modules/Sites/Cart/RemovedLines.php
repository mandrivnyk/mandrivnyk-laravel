<?php

namespace App\Modules\Sites\Cart;

use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Str;

/**
 * P-627: what a visitor can put back after he has taken it out of the cart.
 *
 * The owner's new cart kit asks for «Товар видалено · Повернути» instead of a window that asks «are you
 * sure». The difference is not decoration: a confirmation stops EVERY removal to guard against the rare
 * wrong one, and an undo stops none and mends that one. So a removal happens at once, and what was removed
 * waits here under a token until the visitor puts it back or leaves the page.
 *
 * Several removals in a row can be undone one after another - the slots are a stack, newest first - and a
 * token is spent when it is used, so a second press cannot put the same thing back twice. The stack is
 * short on purpose: it is a hand on the shoulder, not a history of the session.
 */
class RemovedLines
{
    /**
     * `prokat.cart_undone`, and the underscore is the point - the same trap `CartSelection` names: a session
     * key is read with DOT notation, so `prokat.cart.undone` writes this stack INSIDE the cart, as one more
     * line of it. The cart page then reads it as a line and dies on «Undefined array key "product"», which
     * is exactly what happened on the first run of this card.
     */
    public const KEY = 'prokat.cart_undone';

    /** How many removals can wait at once. Beyond this the oldest is forgotten. */
    public const DEPTH = 10;

    public function __construct(private Session $session) {}

    /**
     * @param  array<string, mixed>  $what  everything needed to put the row back exactly as it was
     */
    public function remember(array $what): string
    {
        $token = Str::lower(Str::random(16));
        $slots = $this->all();
        $slots = array_slice([$token => $what] + $slots, 0, self::DEPTH, true);
        $this->session->put(self::KEY, $slots);

        return $token;
    }

    /**
     * The slot named by the token, taken OUT of the stack: a token is spent once, so a second press cannot
     * put the same row back twice.
     *
     * @return array<string, mixed>|null
     */
    public function take(string $token): ?array
    {
        $slots = $this->all();
        $what = $slots[$token] ?? null;
        if ($what === null) {
            return null;
        }

        unset($slots[$token]);
        $this->session->put(self::KEY, $slots);

        return $what;
    }

    /** @return array<string, array<string, mixed>> */
    public function all(): array
    {
        return (array) $this->session->get(self::KEY, []);
    }

    /** P-342: the request has been sent, the cart is spent - and so is what was taken out of it. */
    public function clear(): void
    {
        $this->session->forget(self::KEY);
    }
}
