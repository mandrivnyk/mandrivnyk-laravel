<?php

namespace App\Modules\Sites\Cart;

use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Str;

/**
 * P-341: the rental cart as the visitor's session keeps it - lines of (product, pickup date, return
 * date, quantity) and nothing else. No price, no deposit, no flag about the park: those are worked
 * out when the cart is shown ({@see CartPage}), so a changed tariff never leaves a stale number here.
 *
 * It lives in the session (Redis here), not in a table: a visitor who only opens a catalogue page
 * writes nothing anywhere, an anonymous cart needs no row, and the order that follows (P-342) copies
 * the lines it needs and then empties the cart. It does not ask whether the gear is free, and it does not cap the
 * quantity (ADR 0010): any whole number from 1 is a line.
 */
final class CartStore
{
    public const KEY = 'prokat.cart';

    public function __construct(private readonly Session $session) {}

    /**
     * P-603: which of these lines the next order takes. It hangs off the store rather than being passed
     * in, so every page that already has a cart has the selection too, and the two cannot come apart.
     */
    public function selection(): CartSelection
    {
        return new CartSelection($this->session);
    }

    /**
     * @return array<string, array{product: int, from: string, to: string, quantity: int, variant?: int|null}> by line id, in the order added
     */
    public function all(): array
    {
        return (array) $this->session->get(self::KEY, []);
    }

    /**
     * One more line - or, for the same product, the same period AND the same variant, more of the line
     * already there. P-494: two sizes of one ski bag are two lines, because they are two different things
     * to hand over; a line stored before that card has no `variant` key at all and counts as none.
     */
    public function add(int $product, string $from, string $to, int $quantity, ?int $variant = null): void
    {
        $lines = $this->all();

        foreach ($lines as $id => $line) {
            if ($line['product'] === $product && $line['from'] === $from && $line['to'] === $to && ($line['variant'] ?? null) === $variant) {
                $lines[$id]['quantity'] = self::sum($line['quantity'], $quantity);
                $this->session->put(self::KEY, $lines);

                return;
            }
        }

        $lines[Str::lower(Str::random(12))] = ['product' => $product, 'from' => $from, 'to' => $to, 'quantity' => $quantity, 'variant' => $variant];
        $this->session->put(self::KEY, $lines);
    }

    public function setQuantity(string $id, int $quantity): void
    {
        $lines = $this->all();
        if (isset($lines[$id])) {
            $lines[$id]['quantity'] = $quantity;
            $this->session->put(self::KEY, $lines);
        }
    }

    /**
     * P-627: a line back under its OWN id, exactly as it was - the one thing «Повернути» has to do. It is
     * not `add()`: that would merge it into a line with the same product and dates, and the id a tick is
     * remembered by would be another one.
     *
     * @param  array{product: int, from: string, to: string, quantity: int, variant?: int|null}  $line
     */
    public function put(string $id, array $line): void
    {
        $lines = $this->all();
        $lines[$id] = $line;
        $this->session->put(self::KEY, $lines);
    }

    public function remove(string $id): void
    {
        $lines = $this->all();
        unset($lines[$id]);
        $this->session->put(self::KEY, $lines);
    }

    /** P-342: the request has been sent, the cart is spent. */
    public function clear(): void
    {
        $this->session->forget(self::KEY);
    }

    private static function sum(int $a, int $b): int
    {
        $sum = $a + $b;

        return is_int($sum) ? $sum : PHP_INT_MAX;
    }
}
