{{-- P-326, then P-619, now P-629: the home page in the owner's SOLAR v3 (docs/design/solar-v3-kit) - the
     audited redesign that REPLACES the simpler home of P-619 and, by his decision of 05.11, becomes the base
     look of this theme. P-630 carries the frame to the other pages.

     Variables: $v3Links (SolarLinks), $categories, $kits, $products, $articles, $faq, $jsonLd, and the
     frame's own ($title, $canonical, $alternates, $switch, $socialKind).

     Nothing on this page reads the park - ADR 0010, and `AvailabilityStaysBehindTheBackendTest` keeps it so.
     Every figure is the server's: no price is multiplied by a number of days here (P-508). --}}
@extends('sites.prokat.layouts.v3', ['title' => __('sites.home.title'), 'description' => __('sites.home.description')])

@include('sites.prokat.partials.json-ld', ['blocks' => $jsonLd])

@php
    $money = fn ($value) => number_format($value, 0, '', ' ').' '.__('sites.calculator.currency');
    $icons = '/images/solar/v3/icons.svg';
@endphp

@section('content')
    <section class="hero" aria-labelledby="hero-title">
        {{-- The photograph the kit ships, in WebP and asked for first: it is what the visitor sees before
             anything else (P-619 round six put the heavier PNG here; v3 replaces it). --}}
        <img class="hero-photo" src="/images/solar/v3/hero.webp" alt="{{ __('sites.solar.hero_photo') }}" width="1536" height="1024" fetchpriority="high">
        <div class="hero-copy">
            <p class="eyebrow"><span></span> {{ __('sites.solar.eyebrow') }}</p>
            <h1 id="hero-title">{{ __('sites.solar.hero_title') }}</h1>
            <p class="hero-description">{{ __('sites.solar.hero_text') }}</p>
            <div class="hero-actions">
                <a class="button" href="{{ $v3Links['catalog'] }}">{{ __('sites.solar.hero_catalogue') }} <svg class="icon" aria-hidden="true"><use href="{{ $icons }}#mn-arrow"></use></svg></a>
                <a class="button button-outline" href="{{ $v3Links['kits'] }}">{{ __('sites.solar.hero_kits') }}</a>
            </div>
        </div>
    </section>

    {{-- The two dates go to the catalogue as plain parameters; what binds is the server (P-307, P-508). The
         fields are the storefront's ONE date component (P-340/P-348) and not the kit's hand-written inputs. --}}
    <form class="finder" action="{{ $v3Links['catalog'] }}" method="GET" data-dates
          data-word-past="{{ __('sites.solar.date_past') }}" data-word-backwards="{{ __('sites.solar.date_backwards') }}">
        {{-- P-629 (the owner, 06.11): the name of the field is IN the field while it is empty, where the
             browser would otherwise draw «дд.мм.рррр». The label above it is kept for the screen reader
             and the `for` it carries - it is the only thing that names the input to anything but an eye. --}}
        <div class="field">
            <label class="sr-only" for="v3-start">{{ __('sites.solar.date_from') }}</label>
            <x-storefront.date-input id="v3-start" name="start_date" required :placeholder="__('sites.solar.date_from')" />
        </div>
        <div class="field">
            <label class="sr-only" for="v3-end">{{ __('sites.solar.date_to') }}</label>
            <x-storefront.date-input id="v3-end" name="end_date" required :placeholder="__('sites.solar.date_to')" />
        </div>
        <button class="button" type="submit">{{ __('sites.solar.show') }} <svg class="icon" aria-hidden="true"><use href="{{ $icons }}#mn-search"></use></svg></button>
        <p class="form-error" role="status" data-date-error></p>
    </form>

    <div class="benefits">
        <div><svg class="icon" aria-hidden="true"><use href="{{ $icons }}#mn-shield"></use></svg><span><b>{{ __('sites.solar.benefit_1') }}</b><small>{{ __('sites.solar.benefit_1_text') }}</small></span></div>
        <div><svg class="icon" aria-hidden="true"><use href="{{ $icons }}#mn-clock"></use></svg><span><b>{{ __('sites.solar.benefit_2') }}</b><small>{{ __('sites.solar.benefit_2_text') }}</small></span></div>
        <div><svg class="icon" aria-hidden="true"><use href="{{ $icons }}#mn-box"></use></svg><span><b>{{ __('sites.solar.benefit_3') }}</b><small>{{ __('sites.solar.benefit_3_text') }}</small></span></div>
        <div><svg class="icon" aria-hidden="true"><use href="{{ $icons }}#mn-mountain"></use></svg><span><b>{{ __('sites.solar.benefit_4') }}</b><small>{{ __('sites.solar.benefit_4_text') }}</small></span></div>
    </div>

    @if ($categories !== [])
        <section class="section" id="categories">
            <div class="section-heading">
                <div><p class="eyebrow">{{ __('sites.solar.eyebrow_categories') }}</p><h2>{{ __('sites.solar.categories') }}</h2></div>
                <a class="text-link" href="{{ $v3Links['catalog'] }}">{{ __('sites.solar.whole_catalogue') }} <svg class="icon" aria-hidden="true"><use href="{{ $icons }}#mn-arrow"></use></svg></a>
            </div>
            {{-- Six, as the design draws; WHICH six is the «show on the home page» flag of a category. --}}
            <div class="categories">
                @foreach (array_slice($categories, 0, 6) as $category)
                    @include('sites.prokat.partials.v3.category')
                @endforeach
            </div>
        </section>
    @endif

    @if ($kits !== [])
        <section class="section" id="sn-kits">
            <div class="section-heading">
                <div><p class="eyebrow">{{ __('sites.solar.eyebrow_kits') }}</p><h2>{{ __('sites.solar.kits_heading') }}</h2></div>
            </div>
            <div class="kits">
                @foreach ($kits as $kit)
                    @include('sites.prokat.partials.v3.kit')
                @endforeach
            </div>
        </section>
    @endif

    @if ($products !== [])
        <section class="section" id="gear">
            <div class="section-heading">
                <div><p class="eyebrow">{{ __('sites.solar.eyebrow_products') }}</p><h2>{{ __('sites.solar.products') }}</h2></div>
                <a class="text-link" href="{{ $v3Links['catalog'] }}">{{ __('sites.solar.whole_catalogue') }} <svg class="icon" aria-hidden="true"><use href="{{ $icons }}#mn-arrow"></use></svg></a>
            </div>
            <div class="products">
                @foreach (array_slice($products, 0, 3) as $product)
                    @include('sites.prokat.partials.v3.product')
                @endforeach
            </div>
            <div class="weekend">
                <svg class="icon" aria-hidden="true"><use href="{{ $icons }}#mn-clock"></use></svg>
                <p>{{ __('sites.solar.weekend') }}</p>
                @isset($v3Links['rules'])<a href="{{ $v3Links['rules'] }}">{{ __('sites.solar.terms') }}</a>@endisset
            </div>
        </section>
    @endif

    <section class="how section">
        <div>
            <p class="eyebrow">{{ __('sites.solar.eyebrow_how') }}</p>
            <h2>{{ __('sites.solar.how') }}</h2>
            @isset($v3Links['rules'])<a class="text-link" href="{{ $v3Links['rules'] }}">{{ __('sites.solar.rules') }} <svg class="icon" aria-hidden="true"><use href="{{ $icons }}#mn-arrow"></use></svg></a>@endisset
        </div>
        <ol>
            <li><span class="step">01</span><h3>{{ __('sites.solar.how_1') }}</h3><p>{{ __('sites.solar.how_1_text') }}</p></li>
            <li><span class="step">02</span><h3>{{ __('sites.solar.how_2') }}</h3><p>{{ __('sites.solar.how_2_text') }}</p></li>
            <li><span class="step">03</span><h3>{{ __('sites.solar.how_3') }}</h3><p>{{ __('sites.solar.how_3_text') }}</p></li>
        </ol>
    </section>

    <section class="price-banner" id="sn-prices">
        <div class="price-art"><svg class="icon" aria-hidden="true"><use href="{{ $icons }}#mn-mountain"></use></svg></div>
        <div>
            <p class="eyebrow">{{ __('sites.solar.eyebrow_prices') }}</p>
            <h2>{{ __('sites.solar.prices') }}</h2>
            <p>{{ __('sites.solar.prices_strip') }}</p>
        </div>
        <a class="button button-light" href="{{ $v3Links['catalog'] }}">{{ __('sites.solar.prices_all') }} <svg class="icon" aria-hidden="true"><use href="{{ $icons }}#mn-arrow"></use></svg></a>
    </section>

    @if ($faq !== null)
        <section class="section faq-layout">
            <div>
                <p class="eyebrow">{{ __('sites.solar.eyebrow_faq') }}</p>
                <h2>{{ $faq['title'] }}</h2>
                <a class="phone" href="tel:{{ \App\Modules\Sites\Support\ShopContacts::current()['e164'] }}">{{ \App\Modules\Sites\Support\ShopContacts::current()['display'] }}</a>
                <a class="text-link" href="{{ $faq['link'] }}">{{ __('sites.solar.faq_all') }} <svg class="icon" aria-hidden="true"><use href="{{ $icons }}#mn-arrow"></use></svg></a>
            </div>
            <div class="faqs">
                @foreach ($faq['items'] as [$question, $answer])
                    <details><summary>{{ $question }}<span>+</span></summary><p>{!! str_replace(':faq', $faq['link'], $answer) !!}</p></details>
                @endforeach
            </div>
        </section>
    @endif

    @if ($articles !== [])
        <section class="section journal">
            <div class="section-heading">
                <div><p class="eyebrow">{{ __('sites.solar.eyebrow_journal') }}</p><h2>{{ __('sites.solar.articles') }}</h2></div>
                @isset($v3Links['blog'])<a class="text-link" href="{{ $v3Links['blog'] }}">{{ __('sites.nav.blog') }} <svg class="icon" aria-hidden="true"><use href="{{ $icons }}#mn-arrow"></use></svg></a>@endisset
            </div>
            <div class="articles">
                @foreach (array_slice($articles, 0, 2) as $article)
                    @include('sites.prokat.partials.v3.article')
                @endforeach
            </div>
        </section>
    @endif
@endsection

