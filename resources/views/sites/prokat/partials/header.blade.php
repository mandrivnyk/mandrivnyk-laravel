<header>
    <a href="{{ \App\Modules\Sites\Support\StorefrontUrl::path(app()->getLocale()) }}">{{ __('sites.brand') }}</a>
    @include('sites.prokat.partials.menu')
    {{-- P-421: the contacts of the shop on every page; assembled in ShopContacts, shared with the landings. --}}
    @php($contacts = \App\Modules\Sites\Support\ShopContacts::current())
    <nav aria-label="contacts">
        <a href="tel:{{ $contacts['e164'] }}">{{ $contacts['display'] }}</a>
        <a href="viber://chat?number={{ $contacts['viber'] }}">Viber</a>
        <a href="{{ $contacts['telegram'] }}" target="_blank" rel="noopener">Telegram</a>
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
