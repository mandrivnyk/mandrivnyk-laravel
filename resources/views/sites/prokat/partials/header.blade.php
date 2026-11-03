<header>
    {{-- P-452, owner 24.10: the mark is OUR vector from P-349 (public/images/logo.svg), not the legacy raster - it scales to any size, so 16 px is no longer the ceiling. A link to the home page; the alt is production's own wording. --}}
    {{-- P-548, owner 29.10 (changes P-452 of 24.10): the mark of the live site, replaceable in the shop settings; nothing set = our vector. The width is the live site's own (150, theme `supreme`), so the ribbon's lettering reads. --}}
    @php($mark = \App\Modules\Sites\Support\BrandMark::current())
    <a href="{{ \App\Modules\Sites\Support\StorefrontUrl::path(app()->getLocale()) }}">@if ($mark)<img class="brand-mark brand-mark--set" src="{{ $mark['src'] }}" width="{{ $mark['width'] }}" height="{{ $mark['height'] }}" alt="{{ __('sites.brand_alt') }}">@else<img class="brand-mark" src="/images/logo.svg" width="64" height="64" alt="{{ __('sites.brand_alt') }}">@endif</a>
    {{-- P-549, owner 29.10: the three lines the live site says on every page - where to pick up, how it is brought, what is paid for. The first is the pickup town from the location `shop` (one source, P-390), the other two are the owner's words from the shop settings (one row per locale); a line nobody typed leaves no place, and none leaves no list at all. --}}
    @php($terms = \App\Modules\Sites\Support\HeaderTerms::lines(app()->getLocale()))
    @if ($terms !== [])
        <ul class="shop-terms">
            @foreach ($terms as $term)
                <li>{{ $term }}</li>
            @endforeach
        </ul>
    @endif
    {{-- P-421: the contacts of the shop on every page; assembled in ShopContacts, shared with the landings. --}}
    @php($contacts = \App\Modules\Sites\Support\ShopContacts::current())
    <nav aria-label="contacts">
        <a href="tel:{{ $contacts['e164'] }}">{{ $contacts['display'] }}</a>
        {{-- P-613, owner 03.11: the three ways to write are SIGNS, not words - each a 44x44 px target with 8 px
             between them (WCAG 2.5.5 AAA, Apple HIG 44 pt, Material 48 dp; WCAG 2.2's AA floor is 24). The sign is a
             mask in the stylesheet, as the search, the cart and the person are (P-452, P-453), so the markup stays
             clean and the sign takes the link's own colour. The name does NOT disappear with the word: `aria-label`
             carries it, which is what a screen reader reads and what the tests that pinned these three now ask for.
             The phone stays a VISIBLE number - it is the main contact, and a number one can read is not an icon. --}}
        <a class="contact-way contact-way--viber" href="viber://chat?number={{ $contacts['viber'] }}" aria-label="Viber"></a>
        <a class="contact-way contact-way--telegram" href="{{ $contacts['telegram'] }}" target="_blank" rel="noopener" aria-label="Telegram"></a>
        {{-- P-549: WhatsApp on the Viber number - the live site's own pair (its link goes to +380936008890, the Viber one). --}}
        <a class="contact-way contact-way--whatsapp" href="{{ $contacts['whatsapp'] }}" target="_blank" rel="noopener" aria-label="WhatsApp"></a>
    </nav>
    {{-- P-433 / ADR 0037: the way in for a guest; for a signed-in buyer the cabinet and the way out. A page has a session only where the visitor's cookie was (StartSessionWhereCookieIs), so without one this is the guest's. --}}
    @php($signedIn = request()->hasSession() ? auth('customer')->user() : null)
    <nav aria-label="account">
        @if ($signedIn)
            <a href="{{ \App\Modules\Sites\Support\StorefrontUrl::path(app()->getLocale(), 'account') }}">{{ $signedIn->name }}</a>
            {{-- The cabinet page has its own way out (P-424); a second button of the same name on one screen makes a script or a person press the wrong one. --}}
            @unless (str_ends_with((string) request()->route()?->getName(), '.account.home'))
                <form method="post" action="{{ \App\Modules\Sites\Support\StorefrontUrl::path(app()->getLocale(), 'account/logout') }}">
                    @csrf
                    {{-- No `type`: a button in a form submits by default, and the checkout tests (and any script) find THEIR button as `button[type=submit]` - the first one on the page would be this. --}}
                    <button>{{ __('sites.account.logout') }}</button>
                </form>
            @endunless
        @else
            <a href="{{ \App\Modules\Sites\Support\StorefrontUrl::path(app()->getLocale(), 'account/login') }}">{{ __('sites.account.login') }}</a>
        @endif
    </nav>
    {{-- P-453: the search, a GET form to production's own address. Its own node between the account and the language switch: the navs are pinned word for word by tests, and on a wide screen it fits the row between them; on a phone CSS puts it after the language switch (`order`), where it shares that row, so the first screen of a product still holds its price (P-450). The button is an icon (a mask, as the cart's and the person's, P-452) with the word in its aria-label. --}}
    <form class="site-search" role="search" method="get" action="{{ \App\Modules\Sites\Support\StorefrontUrl::path(app()->getLocale(), 'search') }}">
        <input class="site-search__field" type="search" name="query" value="{{ request()->routeIs('prokat.*.search') ? \Illuminate\Support\Str::limit((string) (is_string(request()->query('query')) ? request()->query('query') : ''), 100, '') : '' }}" maxlength="100" autocomplete="off" placeholder="{{ __('sites.search.placeholder') }}" aria-label="{{ __('sites.search.label') }}">
        <button class="site-search__button" aria-label="{{ __('sites.search.button') }}"></button>
    </form>
    <nav aria-label="language">
        @foreach ($switch as $locale => $href)
            @if ($locale === app()->getLocale())
                <span>{{ __('sites.language.'.$locale) }}</span>
            @else
                <a href="{{ $href }}" hreflang="{{ $locale }}">{{ __('sites.language.'.$locale) }}</a>
            @endif
        @endforeach
    </nav>
    {{-- P-554, owner 29.10: the cart is the LAST thing of the header, the rightmost of its row of controls (contacts, account, search, language, cart). The home link is gone from the menu: the mark above is the same link (it goes to the same address), and its alt is what a reader without pictures follows. --}}
    @include('sites.prokat.partials.menu')
</header>
