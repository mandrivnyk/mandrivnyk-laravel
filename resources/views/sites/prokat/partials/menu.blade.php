<nav aria-label="menu">
    <ul>
        {{-- P-452, owner 24.10: no count beside the word. P-549, owner 29.10 CHANGES that: the live site's "Кошик (2) на суму 1 100 грн"
             comes back, and only where there is something to say. A page has a session only where the visitor's cookie already was (ADR 0037),
             so a visitor with none costs nothing; an empty cart is the bare word, as before. The numbers are the cart page's own (CartSummary). --}}
        @php($cart = \App\Modules\Sites\Support\CartSummary::current())
        {{-- P-593: the two sentences the script puts here when a line goes in without a page change - the summary
             with `%c`/`%s` where the numbers go, and the bare word for an emptied cart. The words stay in the
             language files; the link's text is the only thing the script writes. --}}
        <li><a href="{{ \App\Modules\Sites\Support\StorefrontUrl::path(app()->getLocale(), 'cart') }}" data-cart-link
               data-cart-word="{{ __('sites.cart.link') }}"
               data-cart-summary="{{ __('sites.cart.summary', ['count' => '%c', 'sum' => '%s']) }}">{{ $cart === null ? __('sites.cart.link') : __('sites.cart.summary', ['count' => $cart['count'], 'sum' => \App\Modules\Sites\Support\CartSummary::sumText($cart['sum'])]) }}</a></li>
    </ul>
</nav>
