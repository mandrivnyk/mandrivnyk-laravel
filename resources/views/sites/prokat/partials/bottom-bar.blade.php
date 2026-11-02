{{-- P-589: the sticky bar at the bottom of every storefront page - the three guest lists and the cart.
     Legacy's own `index.fixed-toolbar.html` (theme supreme): four cells, each an icon, a word and a count;
     the cart cell also carries the sum, and it is the target the picture flies to (P-593 aims at [data-bar-node="cart"],
     as legacy aims at #ft_cart).

     The counts of the three lists are read from the visitor's cookie by the SERVER (GuestLists), so they stand
     without a script. The cart's two numbers are CartSummary's - the same ones the header prints, so the number at
     the top and the number at the bottom cannot disagree (P-549). Nothing here is worked out: both readings are of
     what is already there.

     Filling the three lists is P-590/591/592; this card gives them their place, their counter and the highlight. --}}
@php($bar = \App\Modules\Sites\Support\GuestLists::LISTS)
@php($barCart = \App\Modules\Sites\Support\CartSummary::current())
<nav class="bottom-bar" aria-label="{{ __('sites.bar.label') }}" data-bottom-bar
     {{-- The two sentences a reader HEARS instead of a bare digit, with `%s` where the number goes: the script
          moves the label with the count, and the words stay in the language files where every other word is. --}}
     data-bar-count-label="{{ __('sites.bar.count', ['count' => '%s']) }}"
     data-bar-cart-label="{{ __('sites.bar.cart_count', ['count' => '%s']) }}">
    <ul>
        @foreach ($bar as $node => $cookie)
            @php($many = \App\Modules\Sites\Support\GuestLists::count($cookie))
            <li data-bar-node="{{ $node }}">
                <a href="{{ \App\Modules\Sites\Support\StorefrontUrl::path(app()->getLocale(), $node) }}" rel="nofollow">
                    <span class="bottom-bar__word">{{ __('sites.bar.'.$node) }}</span>
                    <span class="bottom-bar__count" data-bar-count aria-label="{{ __('sites.bar.count', ['count' => $many]) }}">{{ $many }}</span>
                </a>
            </li>
        @endforeach
        <li data-bar-node="cart">
            <a href="{{ \App\Modules\Sites\Support\StorefrontUrl::path(app()->getLocale(), 'cart') }}" rel="nofollow">
                <span class="bottom-bar__word">{{ __('sites.cart.link') }}</span>
                <span class="bottom-bar__count" data-bar-count aria-label="{{ __('sites.bar.cart_count', ['count' => $barCart === null ? 0 : $barCart['count']]) }}">{{ $barCart === null ? 0 : $barCart['count'] }}</span>
                {{-- An empty cart has no sum to name: legacy hides it too (`#ft_cart .empty .cart_total`). The node
                     stays in the markup, because the script fills it when the first line goes in (P-593). --}}
                <span class="bottom-bar__sum" data-bar-sum>{{ $barCart === null ? '' : \App\Modules\Sites\Support\CartSummary::sumText($barCart['sum']) }}</span>
            </a>
        </li>
    </ul>
</nav>
{{-- The bar stands without this file; it is the one place that knows where a count lives and how long the
     flash lasts, so P-590/591/592 and P-593 change the bar through it and not by hand. --}}
<script src="/js/bottom-bar.js?v={{ filemtime(public_path('js/bottom-bar.js')) }}" defer></script>
{{-- P-590: the one place that reads and writes the three guest-list cookies, on every page: the product page
     records the view, a list page takes a thing off the list, and the buttons of P-591/592 toggle. --}}
<script src="/js/guest-lists.js?v={{ filemtime(public_path('js/guest-lists.js')) }}" defer></script>
