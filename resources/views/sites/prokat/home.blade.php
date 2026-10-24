{{-- P-326: the home page. Variables: $jsonLd (App\Modules\Sites\Seo\HomeJsonLd), $services (title, body, body2, url), $intents (url, title, text),
     $rootCategories and $popularCategories (name, url, image), $priceTable (RentalPriceTable::build() with no category, or null), $collections (heading, products as in a category
     listing), $faq (title, items [question, answer html, answer text], link; null where the language has none).
     Nothing here may touch the park's stock or bookings (ADR 0010). --}}
@extends('sites.prokat.layouts.app', ['title' => __('sites.home.title'), 'description' => __('sites.home.description')])

@include('sites.prokat.partials.json-ld', ['blocks' => $jsonLd])

@section('content')
    <h1>{{ __('sites.home.h1') }}</h1>

    <div class="home-services">
        @foreach ($services as $service)
            <figure class="home-service">
                <a href="{{ $service['url'] }}" aria-label="{{ $service['title'] }}">
                    <h3>{{ $service['title'] }}</h3>
                    <p>{{ $service['body'] }}@if ($service['body2'] !== null) <span class="home-service__more">{{ $service['body2'] }} →</span>@endif</p>
                </a>
            </figure>
        @endforeach
    </div>

    <section class="home-intents" aria-label="{{ __('home.intents_label') }}">
        <ul>
            @foreach ($intents as $intent)
                <li><h3><a href="{{ $intent['url'] }}">{{ $intent['title'] }}</a></h3><p>{{ $intent['text'] }}</p></li>
            @endforeach
        </ul>
    </section>

    @if ($rootCategories !== [])
        <ul class="home-categories home-categories--roots">
            @foreach ($rootCategories as $category)
                @include('sites.prokat.partials.home-category', ['category' => $category])
            @endforeach
        </ul>
    @endif

    @if ($popularCategories !== [])
        <div class="title">{{ __('home.popular') }}</div>
        <ul class="home-categories home-categories--popular">
            @foreach ($popularCategories as $category)
                @include('sites.prokat.partials.home-category', ['category' => $category])
            @endforeach
        </ul>
    @endif

    @if ($priceTable !== null)
        @include('sites.prokat.partials.price-table', ['table' => $priceTable])
    @endif

    @foreach ($collections as $collection)
        <section class="home-collection" data-collection="{{ $collection['slug'] }}">
            <div class="title">{{ $collection['heading'] }}</div>
            <ul class="products">
                @foreach ($collection['products'] as $product)
                    @include('sites.prokat.partials.product-card', ['product' => $product])
                @endforeach
            </ul>
        </section>
    @endforeach

    @if ($faq !== null)
        <section class="faq-block" id="faq">
            <h2>{{ $faq['title'] }}</h2>
            @foreach ($faq['items'] as $index => [$question, $answer])
                <details{{ $index < 2 ? ' open' : '' }}>
                    <summary>{{ $question }}</summary>
                    <p>{!! str_replace(':faq', $faq['link'], $answer) !!}</p>
                </details>
            @endforeach
        </section>
    @endif
@endsection
