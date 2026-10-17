{{-- P-305: a category page. Variables: $jsonLd (P-315, App\Modules\Sites\Seo\CatalogueJsonLd: the page's structured-data blocks), $name, $metaTitle and $metaDescription (P-314, App\Modules\Sites\Seo\PageMeta), $products (name, url, image, price), $subcategories
     (name, url, image), $description (html or null), $pageLinks (see PageLinks), $priceTable
     (RentalPriceTable::build(), first page only, or null). Nothing here
     may touch the park's stock or bookings (ADR 0010). --}}
@extends('sites.prokat.layouts.app', ['title' => $metaTitle, 'description' => $metaDescription])

@include('sites.prokat.partials.json-ld', ['blocks' => $jsonLd])

@section('content')
    <h1>{{ $name }}</h1>

    @if ($subcategories !== [])
        <ul class="subcategories">
            @foreach ($subcategories as $sub)
                <li>
                    <a href="{{ $sub['url'] }}">
                        @if ($sub['image'])
                            <x-catalogue.picture :image="$sub['image']" :alt="$sub['name']" />
                        @endif
                        <span>{{ $sub['name'] }}</span>
                    </a>
                </li>
            @endforeach
        </ul>
    @endif

    @if ($products !== [])
        <ul class="products">
            @foreach ($products as $product)
                @include('sites.prokat.partials.product-card', ['product' => $product])
            @endforeach
        </ul>

        @include('sites.prokat.partials.pagination', ['links' => $pageLinks])
    @elseif ($subcategories === [])
        <p>{{ __('sites.category.empty') }}</p>
    @endif

    @if ($description !== null)
        <div class="category-description">{!! $description !!}</div>
    @endif

    @if ($priceTable !== null)
        @include('sites.prokat.partials.price-table', ['table' => $priceTable])
    @endif
@endsection
