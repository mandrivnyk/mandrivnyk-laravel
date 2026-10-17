{{-- P-305: one product in a listing. $product: name, url, image (CatalogueImage or null), price
     (whole hryvnias or null). The price is the product's own ADR 0023 price, from its variants;
     a product with none shows no price at all, not a zero. --}}
<li>
    <a href="{{ $product['url'] }}">
        @if ($product['image'])
            <x-catalogue.picture :image="$product['image']" :alt="$product['name']" />
        @endif
        <span>{{ $product['name'] }}</span>
    </a>
    @if ($product['price'] !== null)
        <p>{{ __('sites.category.price') }}: {{ number_format($product['price'], 0, '', ' ') }} {{ __('sites.category.currency') }}</p>
    @endif
</li>
