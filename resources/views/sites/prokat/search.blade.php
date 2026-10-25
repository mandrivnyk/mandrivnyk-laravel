{{-- P-453: the result of a search. Variables: $shown (the words searched, as the search read them), $metaTitle, $products (the cards of
     the category page: ProductCards::of), $found (how many products in all), $pageLinks (see PageLinks), $noindex. Production's page:
     a heading with the query, the list, a line when nothing is found. Nothing here may touch the park's stock or bookings (ADR 0010). --}}
@extends('sites.prokat.layouts.app', ['title' => $metaTitle])

@section('content')
    @if ($shown === '')
        <h1>{{ __('sites.search.h1_empty') }}</h1>
        <p>{{ __('sites.search.ask') }}</p>
    @else
        <h1>{{ __('sites.search.h1', ['query' => $shown]) }}</h1>

        @if ($found === 0)
            <p>{{ __('sites.search.none') }}</p>
            <p>{{ __('sites.search.hint') }}</p>
        @else
            <p class="search-count">{{ __('sites.search.count', ['count' => $found]) }}</p>
            <div id="product-list">
                <ul class="products">
                    @foreach ($products as $product)
                        @include('sites.prokat.partials.product-card', ['product' => $product, 'depositAs' => 'sum'])
                    @endforeach
                </ul>
            </div>

            @include('sites.prokat.partials.pagination', ['links' => $pageLinks])
        @endif
    @endif
@endsection
