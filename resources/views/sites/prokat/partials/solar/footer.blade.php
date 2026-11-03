{{-- P-619: the SOLAR footer. Our contacts, our pages, our mark. --}}
@php($contacts = \App\Modules\Sites\Support\ShopContacts::current())
<footer class="sn-footer">
    <div>
        @php($mark = \App\Modules\Sites\Support\BrandMark::current())
        <span class="sn-logo"><a href="{{ $solarLinks['home'] }}">@if ($mark)<img class="brand-mark brand-mark--set" src="{{ $mark['src'] }}" width="{{ $mark['width'] }}" height="{{ $mark['height'] }}" alt="{{ __('sites.brand_alt') }}">@else<img class="brand-mark" src="/images/logo.svg" width="64" height="64" alt="{{ __('sites.brand_alt') }}">@endif</a></span>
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
