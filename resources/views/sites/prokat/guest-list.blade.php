{{-- P-590/591: a page of one guest list - «Переглянуті» or «Вибране». Variables: $list (the list's name, also the
     last segment of the address and the node of the bottom bar), $heading, $empty, $metaTitle, $metaDescription,
     $products (the catalogue's own cards, ProductCards::of, in the order the cookie holds), $homeUrl, $noindex.
     The cards are the same ones a category prints; the only addition is the button that takes one off the list,
     which the script does in the browser - the server never writes this cookie. Nothing of the park (ADR 0010). --}}
@extends('sites.prokat.layouts.app', ['title' => $metaTitle, 'description' => $metaDescription])

@section('content')
    <h1>{{ $heading }}</h1>

    @if ($products !== [])
        <div id="product-list">
            <ul class="products" data-list-page="{{ $list }}">
                @foreach ($products as $product)
                    @include('sites.prokat.partials.product-card', ['product' => $product, 'removeFrom' => $list])
                @endforeach
            </ul>
        </div>
    @else
        <p class="list-empty">{{ $empty }}</p>
        <p><a href="{{ $homeUrl }}">{{ __('sites.cart.continue') }}</a></p>
    @endif
@endsection
