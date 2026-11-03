{{-- P-619: a card of «Спорядження для ваших мандрівок».

     Every number is the server's. The rent is the TARIFF for a named term (P-307, P-508): the label says
     which term, because «за 2 доби» written over a price for another one is the kind of quiet lie this
     project keeps paying for. The deposit is ours (P-464), the purchase price is the used one (P-507).
     A product with no rent, no deposit or nothing to buy simply does not print that part. --}}
<article class="sn-product">
    <a href="{{ $product['url'] }}" class="sn-product-image">
        @if ($product['image'])
            <x-catalogue.picture :image="$product['image']" :alt="$product['name']" />
        @endif
    </a>
    <div class="sn-product-title">
        <h3><a href="{{ $product['url'] }}">{{ $product['name'] }}</a></h3>
    </div>
    @if ($product['rent'] !== null)
        <div class="sn-rental">
            <small>{{ __('sites.solar.rent_for', ['days' => $product['rent_days']]) }}</small>
            <strong>{{ $money($product['rent']) }}</strong>
        </div>
    @endif
    @if ($product['deposit'] !== null)
        {{-- P-464/P-492: the deposit is written by ONE component on every surface of the storefront, and this
             card is no exception - `only="sum"` is the bare number the design's line asks for. --}}
        <p class="deposit sn-deposit">{{ __('sites.deposit.label') }}: <x-storefront.deposit :sum="$product['deposit']" only="sum" />@isset($solarLinks['rules']) · <a href="{{ $solarLinks['rules'] }}">{{ __('sites.solar.terms') }}</a>@endisset</p>
    @endif
    <a class="sn-button" href="{{ $product['url'] }}">{{ __('sites.solar.choose_dates') }}</a>
    {{-- P-619 (the owner's review of 03.11, finding 8): «обране» and «порівняння» belong on the card, and
         they are the storefront's own component (P-591/P-599) - the same button, the same API, and the state
         comes from the SERVER so it is drawn right and does not flicker. --}}
    <div class="card-lists sn-product-lists">
        <x-storefront.list-toggle list="favourites" :product="$product['id']" :active="\App\Modules\Sites\Support\GuestLists::has(\App\Modules\Sites\Support\GuestLists::FAVOURITES, $product['id'])" />
        <x-storefront.list-toggle list="compare" :product="$product['id']" :active="\App\Modules\Sites\Support\GuestLists::has(\App\Modules\Sites\Support\GuestLists::COMPARE, $product['id'])" />
    </div>
    {{-- P-478: a thing that is SOLD and not let out has its own line, written by the storefront's one place
         for it; a used piece beside a rental keeps the design's own wording. --}}
    @if ($product['sale'] !== null)
        <div class="sn-buy">
            @include('sites.prokat.partials.sale-price', ['prices' => ['sale' => $product['sale']]])
            <a class="sn-button sn-outline sn-small" href="{{ $product['url'] }}">{{ __('sites.solar.buy') }}</a>
        </div>
    @elseif ($product['buy'] !== null)
        <div class="sn-buy">
            <strong>{{ __('sites.solar.buy_used', ['price' => $money($product['buy'])]) }}</strong>
            <a class="sn-button sn-outline sn-small" href="{{ $product['url'] }}">{{ __('sites.solar.buy') }}</a>
        </div>
    @endif
</article>
