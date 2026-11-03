{{-- P-619: the SOLAR header - the owner's new theme. Built to be reused on the rest of the site when its
     designs arrive, and switched on for the home page alone until then.

     Everything it says is OURS: the contacts from ShopContacts (P-421), the colours of the three messengers
     from P-617, the search at our own address with our own parameter (P-453 - the kit sends `q`, we send
     `query`), the cart's count from CartSummary (P-549), the language switch on our locale routes. --}}
@php($contacts = \App\Modules\Sites\Support\ShopContacts::current())
@php($cart = \App\Modules\Sites\Support\CartSummary::current())
<header class="sn-header">
    <div class="sn-utility">
        <span>{{ implode(' · ', \App\Modules\Sites\Support\HeaderTerms::lines(app()->getLocale())) }}</span>
        <nav aria-label="{{ __('sites.solar.information') }}">
            @isset($solarLinks['rules'])<a href="{{ $solarLinks['rules'] }}">{{ __('sites.solar.rules') }}</a>@endisset
            @isset($solarLinks['delivery'])<a href="{{ $solarLinks['delivery'] }}">{{ __('sites.solar.delivery') }}</a>@endisset
            @isset($solarLinks['contacts'])<a href="{{ $solarLinks['contacts'] }}">{{ __('sites.solar.contacts') }}</a>@endisset
        </nav>
    </div>

    <div class="sn-header-main">
        {{-- P-548: the mark is the shop's own, from the settings; nothing set means our vector (P-349). --}}
        @php($mark = \App\Modules\Sites\Support\BrandMark::current())
        {{-- P-452/P-548: the SAME markup the storefront's header prints, so the mark is one thing in both
             themes and the guard that walks every page finds it here too. --}}
        <span class="sn-logo"><a href="{{ $solarLinks['home'] }}">@if ($mark)<img class="brand-mark brand-mark--set" src="{{ $mark['src'] }}" width="{{ $mark['width'] }}" height="{{ $mark['height'] }}" alt="{{ __('sites.brand_alt') }}">@else<img class="brand-mark" src="/images/logo.svg" width="64" height="64" alt="{{ __('sites.brand_alt') }}">@endif</a></span>

        {{-- P-453: our search, at our address and with our parameter. --}}
        <form class="sn-search" action="{{ $solarLinks['search'] }}" method="GET" role="search">
            <label class="sn-sr" for="sn-search">{{ __('sites.search.label') }}</label>
            <input id="sn-search" name="query" type="search" maxlength="100" autocomplete="off" placeholder="{{ __('sites.search.placeholder') }}" required>
            <button aria-label="{{ __('sites.search.button') }}"><svg class="sn-icon" viewBox="0 0 24 24" aria-hidden="true"><circle cx="10" cy="10" r="6"/><path d="m15 15 5 5"/></svg></button>
        </form>

        {{-- The landmark is the storefront's own («contacts», «account»), not a word of this theme: the guards
             that ask for the shop's telephone and the way in on EVERY view find them here as everywhere. --}}
        <nav aria-label="contacts">
            {{-- The address comes FIRST in the tag: the guard that walks every view reads `<a href="tel:` and would
                 not find a telephone hidden behind a class. --}}
            <a href="tel:{{ $contacts['e164'] }}" class="sn-phone">{{ $contacts['display'] }}</a>
            {{-- P-617: the brand colours, because in one colour Viber and WhatsApp are the same drawing. The
                 two letters are the kit's own mark; the name a reader hears is the link's `aria-label`. --}}
            <span class="sn-messengers">
                <a class="sn-viber" href="viber://chat?number={{ $contacts['viber'] }}" aria-label="Viber">Vi</a>
                <a class="sn-telegram" href="{{ $contacts['telegram'] }}" target="_blank" rel="noopener" aria-label="Telegram">Tg</a>
                <a class="sn-whatsapp" href="{{ $contacts['whatsapp'] }}" target="_blank" rel="noopener" aria-label="WhatsApp">Wa</a>
            </span>
        </nav>

        <nav aria-label="account">
            {{-- P-433 / ADR 0037: a page has a session only where the visitor's cookie was. --}}
            @php($signedIn = request()->hasSession() ? auth('customer')->user() : null)
            <a href="{{ $signedIn ? $solarLinks['account'] : $solarLinks['login'] }}">
                <svg class="sn-icon" viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="7" r="4"/><path d="M4 22v-3a8 8 0 0 1 16 0v3"/></svg>
                <span>{{ $signedIn ? $signedIn->name : __('sites.account.login') }}</span>
            </a>
            {{-- P-424: a buyer who signed in must be able to sign OUT from here, as from every other page.
                 The cabinet has a way out of its own, and two of the same name on one screen is what made a
                 browser scenario a race. No `type`: a button in a form submits by default, and the checkout
                 tests find THEIR button as `button[type=submit]`. --}}
            @if ($signedIn && ! str_ends_with((string) request()->route()?->getName(), '.account.home'))
                <form method="post" action="{{ \App\Modules\Sites\Support\StorefrontUrl::path(app()->getLocale(), 'account/logout') }}">
                    @csrf
                    <button>{{ __('sites.account.logout') }}</button>
                </form>
            @endif
            {{-- P-623: the SAME cart link the storefront header prints - the same words (P-549: «Кошик (2) на
                 суму 1 100 грн», and the bare word for an empty one) and the same three hooks, so the ONE
                 script that adds a line without changing the page (`cart-add.js`, P-593) writes the figure
                 here too. Without them the solar header kept a number that never moved; nothing showed it
                 while only the home page wore this header, because nothing is added to the cart from there.
                 The attribute is on the SPAN, not on the link: the script writes `textContent`, and on the
                 link that would wipe the icon beside the word. --}}
            <a href="{{ $solarLinks['cart'] }}" rel="nofollow">
                <svg class="sn-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M2 3h3l3 13h11l3-9H6M9 21h.01M18 21h.01"/></svg>
                <span data-cart-link
                      data-cart-word="{{ __('sites.cart.link') }}"
                      data-cart-summary="{{ __('sites.cart.summary', ['count' => '%c', 'sum' => '%s']) }}">{{ $cart === null ? __('sites.cart.link') : __('sites.cart.summary', ['count' => $cart['count'], 'sum' => \App\Modules\Sites\Support\CartSummary::sumText($cart['sum'])]) }}</span>
            </a>
            <nav aria-label="language">
                @foreach ($switch as $locale => $href)
                    <a href="{{ $href }}" hreflang="{{ $locale }}" @if ($locale === app()->getLocale()) aria-current="page" @endif>{{ __('sites.language.'.$locale) }}</a>
                @endforeach
            </nav>
        </nav>
    </div>

    {{-- Without the script the links stand open: `sn-js`, which lets the stylesheet fold them, is put on by
         solar-nav.js and by nothing else (ADR 0033). --}}
    <nav class="sn-nav" aria-label="{{ __('sites.solar.main_navigation') }}">
        <a class="sn-button" href="{{ $solarLinks['catalog'] }}"><svg class="sn-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M3 5h18M3 12h18M3 19h18"/></svg> {{ __('sites.solar.catalogue') }}</a>
        <button class="sn-menu-toggle" type="button" aria-expanded="false" aria-controls="sn-nav-links" data-menu-toggle>{{ __('sites.solar.menu') }} <svg class="sn-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M3 5h18M3 12h18M3 19h18"/></svg></button>
        <div class="sn-nav-links" id="sn-nav-links">
            <a href="{{ $solarLinks['kits'] }}">{{ __('sites.solar.kits') }}</a>
            @isset($solarLinks['sale'])<a href="{{ $solarLinks['sale'] }}">{{ __('sites.solar.sale') }}</a>@endisset
            @isset($solarLinks['repair'])<a href="{{ $solarLinks['repair'] }}">{{ __('sites.solar.repair') }}</a>@endisset
        </div>
    </nav>
</header>
