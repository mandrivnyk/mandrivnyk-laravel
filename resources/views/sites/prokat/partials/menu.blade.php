<nav aria-label="menu">
    <ul>
        <li><a href="{{ \App\Modules\Sites\Support\StorefrontUrl::path(app()->getLocale()) }}">{{ __('sites.menu.home') }}</a></li>
        {{-- P-452, owner 24.10: no count beside the word. P-549, owner 29.10 CHANGES that: the live site's "Кошик (2) на суму 1 100 грн"
             comes back, and only where there is something to say. A page has a session only where the visitor's cookie already was (ADR 0037),
             so a visitor with none costs nothing; an empty cart is the bare word, as before. The numbers are the cart page's own (CartSummary). --}}
        @php($cart = \App\Modules\Sites\Support\CartSummary::current())
        <li><a href="{{ \App\Modules\Sites\Support\StorefrontUrl::path(app()->getLocale(), 'cart') }}">{{ $cart === null ? __('sites.cart.link') : __('sites.cart.summary', ['count' => $cart['count'], 'sum' => number_format($cart['sum'], 0, '', ' ').' '.__('sites.calculator.currency')]) }}</a></li>
    </ul>
</nav>
