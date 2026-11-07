{{-- P-629: the header of SOLAR v3. Everything it says is OURS: the contacts from ShopContacts (P-421), the
     terms from the settings (P-549), the search at our own address with our own parameter (P-453 - the kit
     sends `q`, we send `query`), the cart's count and sum from CartSummary (P-549/P-593), the language
     switch on our locale routes.

     The three messenger marks are P-617's own, in their brand colours, and NOT the sprite's monochrome ones:
     in one colour Viber and WhatsApp are the same handset in the same bubble. That decision is older than
     this kit and is not undone by it. --}}
@php
    $contacts = \App\Modules\Sites\Support\ShopContacts::current();
    $cart = \App\Modules\Sites\Support\CartSummary::current();
    $terms = \App\Modules\Sites\Support\HeaderTerms::lines(app()->getLocale());
    $signedIn = request()->hasSession() ? auth('customer')->user() : null;
    $icons = '/images/solar/v3/icons.svg';
    // P-633 (the owner's design of 07.11): the catalogue stands in the header itself. The data is the menu's
    // own - the very tree the side catalogue is drawn from - and `StorefrontMenu::for` keeps its answer for
    // the request, so asking it here costs no second set of queries. The menu is told where the visitor
    // stands, the same way the frame of the older theme tells it (P-451), so the branch he is in is open.
    $navMenu = \App\Modules\Sites\Support\StorefrontMenu::for(
        app()->getLocale(),
        str_ends_with((string) request()->route()?->getName(), '.category') ? (string) request()->route('slug') : null
    );
@endphp
<header class="site-header">
    <div class="utility container">
        <span>{{ implode(' · ', $terms) }}</span>
        <nav aria-label="{{ __('sites.solar.information') }}">
            @isset($v3Links['rules'])<a href="{{ $v3Links['rules'] }}">{{ __('sites.solar.rules') }}</a>@endisset
            @isset($v3Links['delivery'])<a href="{{ $v3Links['delivery'] }}">{{ __('sites.solar.delivery') }}</a>@endisset
            @isset($v3Links['contacts'])<a href="{{ $v3Links['contacts'] }}">{{ __('sites.solar.contacts') }}</a>@endisset
        </nav>
        {{-- P-629 (the owner, 06.11): the language switch stands HERE, at the right end of the utility strip
             beside the information links, and not in the main row - which gives the cart the width to write
             its count and its sum without crowding. On a phone the strip drops the information links and
             keeps this one: it is the only way to the other language. --}}
        <nav aria-label="language" class="languages">
            @foreach ($switch as $locale => $href)
                <a href="{{ $href }}" hreflang="{{ $locale }}" @if ($locale === app()->getLocale()) aria-current="page" @endif>{{ __('sites.language.'.$locale) }}</a>
            @endforeach
        </nav>
    </div>
    <div class="header-main container">
        <a class="brand" href="{{ $v3Links['home'] }}"><img class="brand-mark" src="/images/solar/v3/logo.svg" alt="{{ __('sites.brand_alt') }}" width="254" height="54"></a>

        {{-- P-453: our search, at our address and with our parameter. --}}
        <form class="search" role="search" action="{{ $v3Links['search'] }}" method="GET">
            <label class="sr-only" for="v3-search">{{ __('sites.search.label') }}</label>
            <input id="v3-search" name="query" type="search" maxlength="100" autocomplete="off" placeholder="{{ __('sites.solar.search_placeholder') }}" required>
            <button aria-label="{{ __('sites.search.button') }}"><svg class="icon" aria-hidden="true"><use href="{{ $icons }}#mn-search"></use></svg></button>
        </form>

        {{-- The landmark is the storefront's own («contacts», «account»), not a word of this theme: the
             guards that ask for the shop's telephone and the way in on EVERY view find them here as
             everywhere. The address comes FIRST in the tag, because they read the markup literally. --}}
        <nav aria-label="contacts" class="contact-block">
            <a href="tel:{{ $contacts['e164'] }}" class="phone">{{ $contacts['display'] }}</a>
            <div class="messengers">
                <a href="viber://chat?number={{ $contacts['viber'] }}" aria-label="Viber" class="viber"><svg viewBox="0 0 24 24" width="22" height="22" aria-hidden="true" focusable="false"><path fill="#7360F2" d="M6.8 2.6h10.4a3.8 3.8 0 0 1 3.8 3.8v6a3.8 3.8 0 0 1-3.8 3.8h-5.3L7 20.6v-4.4h-.2A3.8 3.8 0 0 1 3 12.4v-6a3.8 3.8 0 0 1 3.8-3.8z"/><path fill="#ffffff" d="M9.3 6.4c.3 0 .5.2.6.4l.7 1.5c.1.3 0 .6-.2.8l-.6.4c.4 1.1 1.2 1.9 2.3 2.3l.4-.6c.2-.2.5-.3.8-.2l1.5.7c.2.1.4.3.4.6-.1 1-.9 1.7-1.9 1.7a5.9 5.9 0 0 1-5.7-5.7c0-1 .7-1.8 1.7-1.9z"/></svg></a>
                <a href="{{ $contacts['telegram'] }}" target="_blank" rel="noopener" aria-label="Telegram" class="telegram"><svg viewBox="0 0 24 24" width="22" height="22" aria-hidden="true" focusable="false"><circle cx="12" cy="12" r="10" fill="#26A5E4"/><path fill="#ffffff" d="M17.6 7.3 15.7 16c-.1.5-.5.6-.9.4l-2.5-1.9-1.2 1.2c-.2.2-.3.2-.5.2l.2-2.5 4.6-4.1c.2-.2 0-.3-.3-.1l-5.7 3.6-2.4-.8c-.5-.2-.5-.5.1-.8l9.6-3.7c.4-.2.8.1.7.8z"/></svg></a>
                <a href="{{ $contacts['whatsapp'] }}" target="_blank" rel="noopener" aria-label="WhatsApp" class="whatsapp"><svg viewBox="0 0 24 24" width="22" height="22" aria-hidden="true" focusable="false"><path fill="#25D366" d="M12 2.4a9.6 9.6 0 0 0-8.2 14.6L2.4 21.6l4.7-1.3A9.6 9.6 0 1 0 12 2.4z"/><path fill="#ffffff" d="M9.3 6.9c.3 0 .5.2.6.4l.7 1.5c.1.3 0 .6-.2.8l-.6.4c.4 1.1 1.2 1.9 2.3 2.3l.4-.6c.2-.2.5-.3.8-.2l1.5.7c.2.1.4.3.4.6-.1 1-.9 1.7-1.9 1.7a5.9 5.9 0 0 1-5.7-5.7c0-1 .7-1.8 1.7-1.9z"/></svg></a>
                <span>{{ __('sites.solar.always_in_touch') }}</span>
            </div>
        </nav>

        <nav aria-label="account" class="v3-account">
            {{-- P-433 / ADR 0037: a page has a session only where the visitor's cookie was. --}}
            <a class="header-action" href="{{ $signedIn ? $v3Links['account'] : $v3Links['login'] }}">
                <svg class="icon" aria-hidden="true"><use href="{{ $icons }}#mn-user"></use></svg>
                <span>{{ $signedIn ? $signedIn->name : __('sites.account.login') }}</span>
            </a>
            {{-- P-424: a buyer who signed in must be able to sign OUT from here, as from every other page. --}}
            @if ($signedIn && ! str_ends_with((string) request()->route()?->getName(), '.account.home'))
                <form method="post" action="{{ \App\Modules\Sites\Support\StorefrontUrl::path(app()->getLocale(), 'account/logout') }}">
                    @csrf
                    <button class="header-action">{{ __('sites.account.logout') }}</button>
                </form>
            @endif
            {{-- P-593: the same three hooks the storefront's header carries, so the one script that adds a
                 line without changing the page writes the figure here too. --}}
            <a class="header-action cart-action" href="{{ $v3Links['cart'] }}" rel="nofollow">
                <svg class="icon" aria-hidden="true"><use href="{{ $icons }}#mn-cart"></use></svg>
                <span data-cart-link
                      data-cart-word="{{ __('sites.cart.link') }}"
                      data-cart-summary="{{ __('sites.cart.summary', ['count' => '%c', 'sum' => '%s']) }}">{{ $cart === null ? __('sites.cart.link') : __('sites.cart.summary', ['count' => $cart['count'], 'sum' => \App\Modules\Sites\Support\CartSummary::sumText($cart['sum'])]) }}</span>
            </a>
        </nav>
    </div>
    {{-- P-633 (the owner's design of 07.11): the catalogue is IN the navigation - «Каталог» opens the whole
         of it, each top section that has sub-sections opens its own, and what does not fit stands under
         «Ще». The shape is the storefront's own and not the kit's (the kit draws plain links): a NAME is a
         link, and the sign that opens is a `<summary>` BESIDE it, never around it. A control inside a
         summary gives the row two meanings at once and Chrome's Issues panel says so (P-600) - the side
         catalogue has been built this way since P-620 and the header is built the same.

         `<details>` and not a scripted menu, for the same reason the tabs are radios (P-459): it opens from
         a press and from the keyboard with no script at all. The script adds only what markup cannot say -
         Escape, a press outside, and one open panel at a time. --}}
    <div class="navigation container">
        {{-- A shop with no catalogue yet gets the plain button it had: a sign that opens an empty panel
             would be a promise of nothing. --}}
        @if ($navMenu['tree'] === [])
            <a class="catalog-button" href="{{ $v3Links['catalog'] }}"><svg class="icon" aria-hidden="true"><use href="{{ $icons }}#mn-menu"></use></svg> {{ __('sites.solar.catalogue') }}</a>
        @else
        <details class="nav-drop nav-drop--catalog" data-nav-drop>
            <summary class="catalog-button" aria-label="{{ __('sites.solar.catalogue') }}"><svg class="icon" aria-hidden="true"><use href="{{ $icons }}#mn-menu"></use></svg> {{ __('sites.solar.catalogue') }} <span class="nav-sign" aria-hidden="true"></span></summary>
            <div class="nav-panel nav-panel--wide">
                <ul>
                    @foreach ($navMenu['tree'] as $root)
                        <li>
                            <a href="{{ $root['url'] }}"{!! $root['current'] ? ' aria-current="page"' : '' !!}>{{ $root['short'] ?? $root['name'] }}</a>
                            @if ($root['children'] !== [])
                                <ul>
                                    @foreach ($root['children'] as $child)
                                        <li><a href="{{ $child['url'] }}"{!! $child['current'] ? ' aria-current="page"' : '' !!}>{{ $child['short'] ?? $child['name'] }}</a></li>
                                    @endforeach
                                </ul>
                            @endif
                        </li>
                    @endforeach
                </ul>
            </div>
        </details>
        @endif
        <button class="menu-toggle" type="button" aria-expanded="false" aria-controls="v3-nav" data-menu-toggle><svg class="icon" aria-hidden="true"><use href="{{ $icons }}#mn-menu"></use></svg> {{ __('sites.solar.menu') }}</button>
        <nav aria-label="{{ __('sites.solar.main_navigation') }}" id="v3-nav">
            @foreach ($navMenu['bar'] as $root)
                @if ($root['children'] === [])
                    <a href="{{ $root['url'] }}"{!! $root['current'] ? ' aria-current="page"' : '' !!}>{{ $root['short'] ?? $root['name'] }}</a>
                @else
                    <span class="nav-branch">
                        <a href="{{ $root['url'] }}"{!! $root['current'] ? ' aria-current="page"' : '' !!}>{{ $root['short'] ?? $root['name'] }}</a>
                        <details class="nav-drop" data-nav-drop>
                            <summary aria-label="{{ __('sites.nav.unfold', ['name' => $root['short'] ?? $root['name']]) }}"><span class="nav-sign" aria-hidden="true"></span></summary>
                            <ul class="nav-panel">
                                @foreach ($root['children'] as $child)
                                    <li><a href="{{ $child['url'] }}"{!! $child['current'] ? ' aria-current="page"' : '' !!}>{{ $child['short'] ?? $child['name'] }}</a></li>
                                @endforeach
                            </ul>
                        </details>
                    </span>
                @endif
            @endforeach
            @if ($navMenu['more'] !== [])
                <details class="nav-drop nav-drop--more" data-nav-drop>
                    <summary>{{ __('sites.nav.more') }} <span class="nav-sign" aria-hidden="true"></span></summary>
                    <ul class="nav-panel">
                        @foreach ($navMenu['more'] as $root)
                            <li><a href="{{ $root['url'] }}"{!! $root['current'] ? ' aria-current="page"' : '' !!}>{{ $root['short'] ?? $root['name'] }}</a></li>
                        @endforeach
                    </ul>
                </details>
            @endif
            <a href="{{ $v3Links['kits'] }}">{{ __('sites.solar.kits') }}</a>
            @isset($v3Links['sale'])<a href="{{ $v3Links['sale'] }}">{{ __('sites.solar.sale') }} <span class="nav-tag">{{ __('sites.solar.sale_tag') }}</span></a>@endisset
            @isset($v3Links['repair'])<a href="{{ $v3Links['repair'] }}">{{ __('sites.solar.repair') }}</a>@endisset
            @isset($v3Links['blog'])<a href="{{ $v3Links['blog'] }}">{{ __('sites.nav.blog') }}</a>@endisset
        </nav>
        <span class="nav-note"><svg class="icon" aria-hidden="true"><use href="{{ $icons }}#mn-mountain"></use></svg> {{ $terms[count($terms) - 1] ?? '' }}</span>
    </div>
</header>
