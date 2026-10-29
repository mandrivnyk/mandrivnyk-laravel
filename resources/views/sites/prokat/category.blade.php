{{-- P-305: a category page. Variables: $jsonLd (P-315, App\Modules\Sites\Seo\CatalogueJsonLd: the page's structured-data blocks), $name, $metaTitle and $metaDescription (P-314, App\Modules\Sites\Seo\PageMeta), $products (name, url, image, price), $subcategories
     (name, url, image), $description (html or null), $pageLinks (see PageLinks), $priceTable
     (RentalPriceTable::build(), first page only, or null), $filter (P-460: the form of the category's filter, or null where the category has none) and $narrowedToNothing (the picked values leave no product), $seo (P-335, CategorySeo::for(): the theme's text blocks of nine categories,
     `before` the list, `below-list` under it (P-561) and `after` the price table, empty for the rest). Nothing here
     may touch the park's stock or bookings (ADR 0010). --}}
@extends('sites.prokat.layouts.app', ['title' => $metaTitle, 'description' => $metaDescription])

@include('sites.prokat.partials.json-ld', ['blocks' => $jsonLd])

@section('content')
    @include('sites.prokat.partials.trail', ['crumbs' => $crumbs])
    <h1>{{ $name }}</h1>

    @foreach ($seo['before'] as $block)
        @include('sites.prokat.partials.category-seo', ['block' => $block])
    @endforeach

    @if ($subcategories !== [])
        @if ($seo['catalogTitle'] !== null)
            <h2 class="seo-landing-catalog-title">{{ $seo['catalogTitle'] }}</h2>
        @endif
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

    @if ($filter !== null)
        @include('sites.prokat.partials.category-filter', ['filter' => $filter])
    @endif

    @if ($products !== [])
        <div id="product-list" class="product-rows">
            <ul class="products">
                @foreach ($products as $product)
                    @include('sites.prokat.partials.product-row', ['product' => $product])
                @endforeach
            </ul>
        </div>

        @include('sites.prokat.partials.pagination', ['links' => $pageLinks])
    @elseif ($narrowedToNothing)
        <p class="filter-none">{{ __('sites.filter.none') }} <a href="{{ $filter['action'] }}">{{ __('sites.filter.reset_all') }}</a>.</p>
    @elseif ($subcategories === [])
        <p>{{ __('sites.category.empty') }}</p>
    @endif

    @foreach ($seo['below-list'] as $block)
        @include('sites.prokat.partials.category-seo', ['block' => $block])
    @endforeach

    @if ($description !== null)
        <div class="category-description">{!! $description !!}</div>
    @endif

    @if ($priceTable !== null)
        @include('sites.prokat.partials.price-table', ['table' => $priceTable])
    @endif

    @foreach ($seo['after'] as $block)
        @include('sites.prokat.partials.category-seo', ['block' => $block])
    @endforeach
@endsection
