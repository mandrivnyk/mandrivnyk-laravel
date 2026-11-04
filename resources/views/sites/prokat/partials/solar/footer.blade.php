{{-- P-619: the SOLAR footer. Our contacts, our pages, our mark. --}}
@php($contacts = \App\Modules\Sites\Support\ShopContacts::current())
<footer class="sn-footer">
    <div>
        {{-- P-619 (the owner's review of 04.11): the mark here is the one the HEADER prints - the designer's
             own, graphite mountains with a sun, shipped with his kit. It is NOT `BrandMark::current()`, which
             holds the live site's raster mark (P-548). That was finding 2 of the 03.11 review: it was put
             right in the header and missed here, so one page wore two different marks, and the one at the
             bottom was the old site's. The storefront's own frame still prints the setting; this theme has a
             mark of its own, and a shop has one mark. --}}
        <span class="sn-logo"><a href="{{ $solarLinks['home'] }}"><img class="brand-mark" src="/images/solar/logo.svg" width="390" height="80" alt="{{ __('sites.brand_alt') }}"></a></span>
        <p>{{ __('sites.solar.about') }}</p>
    </div>
    <div>
        <a class="sn-phone" href="tel:{{ $contacts['e164'] }}">{{ $contacts['display'] }}</a>
        <p>{{ implode(' · ', \App\Modules\Sites\Support\HeaderTerms::lines(app()->getLocale())) }}</p>
    </div>
    <nav aria-label="{{ __('sites.solar.information') }}">
        @isset($solarLinks['rules'])<a href="{{ $solarLinks['rules'] }}">{{ __('sites.solar.rules') }}</a>@endisset
        @isset($solarLinks['delivery'])<a href="{{ $solarLinks['delivery'] }}">{{ __('sites.solar.delivery') }}</a>@endisset
        @isset($solarLinks['contacts'])<a href="{{ $solarLinks['contacts'] }}">{{ __('sites.solar.contacts') }}</a>@endisset
        @isset($solarLinks['privacy'])<a href="{{ $solarLinks['privacy'] }}">{{ __('sites.solar.privacy') }}</a>@endisset
    </nav>
</footer>
