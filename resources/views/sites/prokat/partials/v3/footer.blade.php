{{-- P-629: the footer of SOLAR v3 - four columns. Our contacts, our pages, the mark of this theme.

     The kit's `mobile-dock` is not here: the bar of P-589 is already on every page of this storefront and
     carries the live counters of the four lists (the kit's is a picture of one). --}}
@php
    $contacts = \App\Modules\Sites\Support\ShopContacts::current();
    $terms = \App\Modules\Sites\Support\HeaderTerms::lines(app()->getLocale());
@endphp
<footer class="footer">
    <div class="footer-main container">
        <div class="footer-brand">
            <a class="brand" href="{{ $v3Links['home'] }}"><img class="brand-mark" src="/images/solar/v3/logo.svg" alt="{{ __('sites.brand_alt') }}" width="254" height="54"></a>
            <p>{{ __('sites.solar.about') }}</p>
            <span class="eyebrow">{{ __('sites.solar.eyebrow') }}</span>
        </div>
        <nav aria-label="{{ __('sites.solar.catalogue') }}">
            <h3>{{ __('sites.solar.footer_gear') }}</h3>
            <a href="{{ $v3Links['catalog'] }}">{{ __('sites.solar.catalogue') }}</a>
            <a href="{{ $v3Links['kits'] }}">{{ __('sites.solar.kits') }}</a>
            @isset($v3Links['sale'])<a href="{{ $v3Links['sale'] }}">{{ __('sites.solar.sale') }}</a>@endisset
            @isset($v3Links['repair'])<a href="{{ $v3Links['repair'] }}">{{ __('sites.solar.repair') }}</a>@endisset
            @isset($v3Links['blog'])<a href="{{ $v3Links['blog'] }}">{{ __('sites.nav.blog') }}</a>@endisset
        </nav>
        <nav aria-label="{{ __('sites.solar.information') }}">
            <h3>{{ __('sites.solar.footer_useful') }}</h3>
            @isset($v3Links['faq'])<a href="{{ $v3Links['faq'] }}">{{ __('sites.solar.footer_faq') }}</a>@endisset
            @isset($v3Links['rules'])<a href="{{ $v3Links['rules'] }}">{{ __('sites.solar.rules') }}</a>@endisset
            @isset($v3Links['delivery'])<a href="{{ $v3Links['delivery'] }}">{{ __('sites.solar.delivery') }}</a>@endisset
            @isset($v3Links['privacy'])<a href="{{ $v3Links['privacy'] }}">{{ __('sites.solar.privacy') }}</a>@endisset
        </nav>
        <div class="footer-contacts">
            <h3>{{ __('sites.solar.footer_in_touch') }}</h3>
            <a href="tel:{{ $contacts['e164'] }}" class="phone">{{ $contacts['display'] }}</a>
            <p>{{ implode(' · ', $terms) }}</p>
            @isset($v3Links['contacts'])<a class="text-link" href="{{ $v3Links['contacts'] }}">{{ __('sites.solar.contacts') }}</a>@endisset
        </div>
    </div>
    <div class="footer-bottom container">
        <span>© {{ date('Y') }} {{ __('sites.brand_alt') }}</span>
        @isset($v3Links['privacy'])<a href="{{ $v3Links['privacy'] }}">{{ __('sites.solar.privacy') }}</a>@endisset
    </div>
</footer>
