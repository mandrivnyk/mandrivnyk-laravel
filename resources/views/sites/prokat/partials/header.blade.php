<header>
    {{-- P-452, owner 24.10: the mark is OUR vector from P-349 (public/images/logo.svg), not the legacy raster - it scales to any size, so 16 px is no longer the ceiling. A link to the home page; the alt is production's own wording. --}}
    <a href="{{ \App\Modules\Sites\Support\StorefrontUrl::path(app()->getLocale()) }}"><img class="brand-mark" src="/images/logo.svg" width="64" height="64" alt="{{ __('sites.brand_alt') }}"></a>
    @include('sites.prokat.partials.menu')
    {{-- P-421: the contacts of the shop on every page; assembled in ShopContacts, shared with the landings. --}}
    @php($contacts = \App\Modules\Sites\Support\ShopContacts::current())
    <nav aria-label="contacts">
        <a href="tel:{{ $contacts['e164'] }}">{{ $contacts['display'] }}</a>
        <a href="viber://chat?number={{ $contacts['viber'] }}">Viber</a>
        <a href="{{ $contacts['telegram'] }}" target="_blank" rel="noopener">Telegram</a>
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
    <nav aria-label="language">
        @foreach ($switch as $locale => $href)
            @if ($locale === app()->getLocale())
                <span>{{ __('sites.language.'.$locale) }}</span>
            @else
                <a href="{{ $href }}" hreflang="{{ $locale }}">{{ __('sites.language.'.$locale) }}</a>
            @endif
        @endforeach
    </nav>
</header>
