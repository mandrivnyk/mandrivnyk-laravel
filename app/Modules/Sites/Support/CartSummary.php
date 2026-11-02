<?php

namespace App\Modules\Sites\Support;

use App\Modules\Sites\Cart\CartPage;
use App\Modules\Sites\Cart\CartStore;
use App\Modules\Sites\Cart\SaleCartPage;
use App\Modules\Sites\Cart\SaleCartStore;

/**
 * P-549: what the header says beside the word "Cart" - how many lines are in it and what they cost, as the live site
 * does ("Кошик (2) на суму 1 100 грн"). Nothing is worked out here: the lines and their prices are
 * {@see CartPage} and {@see SaleCartPage}, the very ones the cart page shows, so the header cannot say a number the
 * cart does not.
 *
 * The sum is what the customer PAYS: the rent of the rental lines and the price of the pieces to buy. The deposit is
 * left out on purpose - it is left and comes back, and the cart keeps it a number of its own, never added (CartPage::totals).
 *
 * A page has a session only where the visitor's cookie already was (ADR 0037, StartSessionWhereCookieIs), so a visitor
 * with no cookie has no cart to read and costs nothing: no session, no query. An empty cart, or one whose every line
 * has gone off the site, says nothing.
 */
final class CartSummary
{
    /** Where the one reading of this request is kept. */
    private const ONCE = 'sites.cart.summary';

    /**
     * @return array{count: int, sum: int|float}|null
     *
     * P-589/P-590: read ONCE per request. Two places print this now - the header (P-549) and the bottom bar
     * (P-589) - and each asking on its own meant the cart's lines were built twice on every page a signed-in
     * visitor opens. `HeaderSaysTheTermsTest` counts the queries of the cart page and caught it at 34 against the
     * 33 it was measured at. The memory is the REQUEST's own bag, not a static: a static would carry one request's
     * answer into the next, and a test that adds a line and then opens the cart would read the number from before.
     */
    public static function current(): ?array
    {
        $request = request();
        if (! $request->hasSession()) {
            return null;
        }
        if (! $request->attributes->has(self::ONCE)) {
            $request->attributes->set(self::ONCE, self::read() ?: null);
        }

        return $request->attributes->get(self::ONCE);
    }

    /**
     * P-593: the sum as the storefront writes it - thousands apart, the currency after it. Said once, because three
     * places print it now: the header (P-549), the bottom bar (P-589) and the answer a script gets (CartAnswer).
     * Whole hryvnias, no kopecks, as the owner decided on 2026-10-02.
     */
    public static function sumText(int|float $sum): string
    {
        return number_format($sum, 0, '', ' ').' '.__('sites.calculator.currency');
    }

    /** @return array{count: int, sum: int|float}|false */
    private static function read(): array|false
    {
        $session = request()->session();
        $locale = app()->getLocale();

        $rental = new CartPage(new CartStore($session), $locale);
        $sale = new SaleCartPage(new SaleCartStore($session), $locale);

        $count = count($rental->lines()) + count($sale->lines());
        if ($count === 0) {
            return false;
        }

        return ['count' => $count, 'sum' => $rental->totals()['rent'] + $sale->total()];
    }
}
