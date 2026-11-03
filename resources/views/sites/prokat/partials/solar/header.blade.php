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
        {{-- P-619 (the owner's review of 03.11, finding 2): the mark of THIS theme is the designer's own -
             graphite mountains with a sun over the shop's name - and it ships with his kit
             (`docs/design/*-kit/public/vendor/*/logo.svg`), so nothing is drawn here. It is NOT
             `BrandMark::current()`: that setting holds the live site's raster mark (P-548), which is what
             the storefront header prints and what he saw here by mistake. The alt is the same word in both,
             because it is what a reader follows in place of the picture. --}}
        <span class="sn-logo"><a href="{{ $solarLinks['home'] }}"><img class="brand-mark" src="/images/solar/logo.svg" width="390" height="80" alt="{{ __('sites.brand_alt') }}"></a></span>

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
            {{-- P-619 (the owner's review of 03.11, finding 10): the kit's two-letter discs are replaced by the
                 marks the storefront already draws - P-617's own, in the brand colours, because in one colour
                 Viber and WhatsApp are the same handset in the same bubble. The drawings are OURS and are not
                 pixel copies of anyone's logotype; the name a reader hears is still the link's `aria-label`. --}}
            <span class="sn-messengers">
                <a href="viber://chat?number={{ $contacts['viber'] }}" aria-label="Viber"><svg viewBox="0 0 24 24" width="22" height="22" aria-hidden="true" focusable="false"><path fill="#7360F2" d="M6.8 2.6h10.4a3.8 3.8 0 0 1 3.8 3.8v6a3.8 3.8 0 0 1-3.8 3.8h-5.3L7 20.6v-4.4h-.2A3.8 3.8 0 0 1 3 12.4v-6a3.8 3.8 0 0 1 3.8-3.8z"/><path fill="#ffffff" d="M9.3 6.4c.3 0 .5.2.6.4l.7 1.5c.1.3 0 .6-.2.8l-.6.4c.4 1.1 1.2 1.9 2.3 2.3l.4-.6c.2-.2.5-.3.8-.2l1.5.7c.2.1.4.3.4.6-.1 1-.9 1.7-1.9 1.7a5.9 5.9 0 0 1-5.7-5.7c0-1 .7-1.8 1.7-1.9z"/></svg></a>
                <a href="{{ $contacts['telegram'] }}" target="_blank" rel="noopener" aria-label="Telegram"><svg viewBox="0 0 24 24" width="22" height="22" aria-hidden="true" focusable="false"><circle cx="12" cy="12" r="10" fill="#26A5E4"/><path fill="#ffffff" d="M17.6 7.3 15.7 16c-.1.5-.5.6-.9.4l-2.5-1.9-1.2 1.2c-.2.2-.3.2-.5.2l.2-2.5 4.6-4.1c.2-.2 0-.3-.3-.1l-5.7 3.6-2.4-.8c-.5-.2-.5-.5.1-.8l9.6-3.7c.4-.2.8.1.7.8z"/></svg></a>
                <a href="{{ $contacts['whatsapp'] }}" target="_blank" rel="noopener" aria-label="WhatsApp"><svg viewBox="0 0 24 24" width="22" height="22" aria-hidden="true" focusable="false"><path fill="#25D366" d="M12 2.4a9.6 9.6 0 0 0-8.2 14.6L2.4 21.6l4.7-1.3A9.6 9.6 0 1 0 12 2.4z"/><path fill="#ffffff" d="M9.3 6.9c.3 0 .5.2.6.4l.7 1.5c.1.3 0 .6-.2.8l-.6.4c.4 1.1 1.2 1.9 2.3 2.3l.4-.6c.2-.2.5-.3.8-.2l1.5.7c.2.1.4.3.4.6-.1 1-.9 1.7-1.9 1.7a5.9 5.9 0 0 1-5.7-5.7c0-1 .7-1.8 1.7-1.9z"/></svg></a>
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
