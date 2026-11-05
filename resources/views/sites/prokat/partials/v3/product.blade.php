{{-- P-629: a card of «Спорядження для ваших мандрівок», in the shape v3 draws it.

     Every number is the server's. The rent is the TARIFF for a named term (P-307, P-508) and the label says
     WHICH term - «за 2 доби» written over the price of another one is the quiet lie this project keeps
     paying for. The deposit is written by the one component the whole storefront uses (P-464/P-492), and
     «обране»/«порівняння» are the storefront's own buttons with the state the server already knows
     (P-591/P-599), not the kit's localStorage heart.

     The kit's `product-spec` and `product-description` are not here: a one-line specification and a
     sentence about the model are things our catalogue does not hold for a card, and inventing them is
     inventing content. --}}
<article class="product">
    <div class="product-top">
        <span class="product-badge">{{ __('sites.solar.badge_rent') }}</span>
        <div class="card-lists">
            <x-storefront.list-toggle list="favourites" :product="$product['id']" :active="\App\Modules\Sites\Support\GuestLists::has(\App\Modules\Sites\Support\GuestLists::FAVOURITES, $product['id'])" />
            <x-storefront.list-toggle list="compare" :product="$product['id']" :active="\App\Modules\Sites\Support\GuestLists::has(\App\Modules\Sites\Support\GuestLists::COMPARE, $product['id'])" />
        </div>
    </div>
    <a class="product-photo" href="{{ $product['url'] }}" aria-label="{{ $product['name'] }}">
        @if ($product['image'])
            <x-catalogue.picture :image="$product['image']" :alt="$product['name']" />
        @endif
    </a>
    <div class="product-body">
        <h3><a href="{{ $product['url'] }}">{{ $product['name'] }}</a></h3>
        @if ($product['rent'] !== null)
            <div class="rental-price">
                <span>{{ __('sites.solar.rent_for', ['days' => $product['rent_days']]) }}</span>
                <strong>{{ $money($product['rent']) }}</strong>
            </div>
        @endif
        @if ($product['deposit'] !== null)
            {{-- A `<p>`, and that is not a detail: the storefront writes the deposit in one place (P-464/P-492)
                 and the guards that walk every list read `<p class="deposit…">`. The kit draws a div; the
                 element is the only thing changed, and the line it draws is the same one. --}}
            <p class="deposit">{{ __('sites.deposit.label') }}: <x-storefront.deposit :sum="$product['deposit']" only="sum" />@isset($v3Links['rules']) <a href="{{ $v3Links['rules'] }}">{{ __('sites.solar.terms') }}</a>@endisset</p>
        @endif
        <a class="button" href="{{ $product['url'] }}">{{ __('sites.solar.choose_dates') }} <svg class="icon" aria-hidden="true"><use href="/images/solar/v3/icons.svg#mn-arrow"></use></svg></a>
        @if ($product['sale'] !== null)
            <div class="buy-row">
                @include('sites.prokat.partials.sale-price', ['prices' => ['sale' => $product['sale']]])
                <a href="{{ $product['url'] }}">{{ __('sites.solar.buy') }}</a>
            </div>
        @elseif ($product['buy'] !== null)
            <div class="buy-row">
                <span>{{ __('sites.solar.buy_used', ['price' => $money($product['buy'])]) }}</span>
                <a href="{{ $product['url'] }}">{{ __('sites.solar.buy') }}</a>
            </div>
        @endif
    </div>
</article>
