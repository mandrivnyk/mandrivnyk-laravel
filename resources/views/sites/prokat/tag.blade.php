{{-- P-344: a tag page. Variables: $name, $metaTitle and $metaDescription (App\Modules\Sites\Seo\PageMeta::tag), $products (the cards of
     the category page: ProductCards::of), $pageLinks (see PageLinks), $noindex (NoindexRule). Production's `search.html`: a heading,
     the list, the page links - no sorting, no description, no price table. Nothing here may touch the park's stock or bookings (ADR 0010). --}}
@extends('sites.prokat.layouts.app', ['title' => $metaTitle, 'description' => $metaDescription])

@section('content')
    <h1>{{ $name }}</h1>

    @if ($products !== [])
        <div id="product-list">
            <ul class="products">
                @foreach ($products as $product)
                    @include('sites.prokat.partials.product-card', ['product' => $product, 'depositAs' => 'sum'])
                @endforeach
            </ul>
        </div>

        @include('sites.prokat.partials.pagination', ['links' => $pageLinks])
    @else
        <p>{{ __('sites.tag.empty') }}</p>
    @endif
@endsection
