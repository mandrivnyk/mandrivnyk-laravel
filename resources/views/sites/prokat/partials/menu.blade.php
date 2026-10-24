<nav aria-label="menu">
    <ul>
        <li><a href="{{ \App\Modules\Sites\Support\StorefrontUrl::path(app()->getLocale()) }}">{{ __('sites.menu.home') }}</a></li>
        {{-- P-452, owner 24.10: no count beside the word, though production shows one ("Кошик (0) на суму 0 грн."). Our catalogue pages
             have no session at all (ADR 0037), so reading the cart on every page would be new behaviour plus a cache keyed on the cookie.
             A NAMED divergence, written down in docs/seo/content-parity-2026-10-24.md; do not "fix" it without the owner. --}}
        <li><a href="{{ \App\Modules\Sites\Support\StorefrontUrl::path(app()->getLocale(), 'cart') }}">{{ __('sites.cart.link') }}</a></li>
    </ul>
</nav>
