{{-- P-326, then P-619: the home page, in the owner's SOLAR design (docs/design/solar-kit).

     It is the first step of a redesign of the whole site: the theme - header, navigation, footer - is built
     to be reused ({@see layouts/solar.blade.php} and `partials/solar/`), and switched on HERE alone until
     the owner sends the designs of the other pages.

     Variables: $solarLinks (SolarLinks), $categories, $kits, $products, $articles, $faq, $priceTable,
     $jsonLd, and the frame's own ($title, $canonical, $alternates, $switch, $socialKind).

     Nothing on this page reads the park - ADR 0010, and `AvailabilityStaysBehindTheBackendTest` keeps it so.
--}}
@extends('sites.prokat.layouts.solar', ['title' => __('sites.home.title'), 'description' => __('sites.home.description')])

@include('sites.prokat.partials.json-ld', ['blocks' => $jsonLd])

@php($money = fn ($value) => number_format($value, 0, '', ' ').' '.__('sites.calculator.currency'))

@section('content')
    <section class="sn-hero" aria-labelledby="sn-hero-title">
        <div class="sn-hero-content">
            <p class="sn-eyebrow">{{ __('sites.solar.eyebrow') }}</p>
            <h1 id="sn-hero-title">{{ __('sites.solar.hero_title') }}</h1>
            <p>{{ __('sites.solar.hero_text') }}</p>
            <div class="sn-hero-actions">
                <a class="sn-button" href="{{ $solarLinks['catalog'] }}">{{ __('sites.solar.hero_catalogue') }}</a>
                <a class="sn-button sn-outline" href="{{ $solarLinks['kits'] }}">{{ __('sites.solar.hero_kits') }}</a>
            </div>
        </div>
    </section>

    {{-- The two dates go to the catalogue as plain parameters. What binds is the server: availability and the
         tariff are its business (P-307, P-508), and the script beside this form only says «back to front»
         early and politely. --}}
    <form class="sn-dates" action="{{ $solarLinks['catalog'] }}" method="GET" data-dates
          data-word-past="{{ __('sites.solar.date_past') }}" data-word-backwards="{{ __('sites.solar.date_backwards') }}">
        <div>
            <label for="sn-start">{{ __('sites.cart.pickup') }}</label>
            {{-- P-340/P-348: the storefront writes a date field in ONE place, and this is that place's own
                 component. A field written by hand here would be the second, and `DateInputRuleTest` reads
                 the FILE - so this note cannot spell the attribute either, or it would trip the guard. --}}
            <x-storefront.date-input id="sn-start" name="start_date" required />
        </div>
        <div>
            <label for="sn-end">{{ __('sites.cart.hand_back') }}</label>
            <x-storefront.date-input id="sn-end" name="end_date" required />
        </div>
        <button class="sn-button">{{ __('sites.solar.show') }} <svg class="sn-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M3 12h18m-7-7 7 7-7 7"/></svg></button>
        <p class="sn-date-error" aria-live="polite" data-date-error></p>
    </form>

    @if ($categories !== [])
        <section class="sn-section">
            <div class="sn-heading"><h2>{{ __('sites.solar.categories') }}</h2></div>
            <div class="sn-categories">
                @foreach ($categories as $category)
                    @include('sites.prokat.partials.solar.category')
                @endforeach
            </div>
        </section>
    @endif

    @if ($kits !== [])
        <section class="sn-section" id="sn-kits">
            <div class="sn-heading"><h2>{{ __('sites.solar.kits_heading') }}</h2></div>
            <div class="sn-kits">
                @foreach ($kits as $kit)
                    @include('sites.prokat.partials.solar.kit')
                @endforeach
            </div>
        </section>
    @endif

    @if ($products !== [])
        <section class="sn-section">
            <div class="sn-heading">
                <h2>{{ __('sites.solar.products') }}</h2>
                <a href="{{ $solarLinks['catalog'] }}">{{ __('sites.solar.whole_catalogue') }}</a>
            </div>
            <div class="sn-products">
                @foreach ($products as $product)
                    @include('sites.prokat.partials.solar.product')
                @endforeach
            </div>
            <p class="sn-weekend">{{ __('sites.solar.weekend') }}</p>
        </section>
    @endif

    <section class="sn-how">
        <h2>{{ __('sites.solar.how') }}</h2>
        <ol>
            <li><b>01</b><span>{{ __('sites.solar.how_1') }}</span></li>
            <li><b>02</b><span>{{ __('sites.solar.how_2') }}</span></li>
            <li><b>03</b><span>{{ __('sites.solar.how_3') }}</span></li>
        </ol>
    </section>

    {{-- P-456: our own table of every model's tariff. The kit put a LINK here to a page of prices; we have
         the prices themselves on this page already, so the section holds them instead of sending anybody
         away for what is under their thumb. --}}
    @if ($priceTable !== null)
        <section class="sn-section" id="sn-prices">
            @include('sites.prokat.partials.price-table', ['table' => $priceTable])
        </section>
    @endif

    @if ($faq !== null)
        <section class="sn-faq-section sn-section">
            <h2>{{ $faq['title'] }}</h2>
            <div>
                {{-- The answer is OUR text, from `lang/*/home.php`, and it carries `<strong>` and the one
                     `:faq` the FAQ page's address goes into - exactly as the page printed it before this
                     card. Nothing here comes from a visitor. --}}
                @foreach ($faq['items'] as [$question, $answer])
                    <details class="sn-faq">
                        <summary>{{ $question }}<span aria-hidden="true">+</span></summary>
                        <p>{!! str_replace(':faq', $faq['link'], $answer) !!}</p>
                    </details>
                @endforeach
            </div>
        </section>
    @endif

    @if ($articles !== [])
        <section class="sn-section">
            <div class="sn-heading"><h2>{{ __('sites.solar.articles') }}</h2></div>
            <div class="sn-articles">
                @foreach ($articles as $article)
                    @include('sites.prokat.partials.solar.article')
                @endforeach
            </div>
        </section>
    @endif
@endsection

@section('scripts')
    <script src="/js/solar-nav.js?v={{ filemtime(public_path('js/solar-nav.js')) }}" defer></script>
@endsection
