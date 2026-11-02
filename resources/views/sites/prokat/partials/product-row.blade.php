{{-- P-470: one product as a ROW of a category list, as production writes it (`prokat-products.hub.html` and its `hub-offer.html`):
     the name and the picture, then the weight, the rental chips and a button to the product. $product: ProductCards::of - name, url, image,
     weight (ProductWeight: text or null), prices (CardPrices::of + deposit_part).
     Not the tile: `partials/product-card` is shared by six pages and stays what it is. The chips are the product page's own `.tariff` cells
     (one rule, `.tariff--row` is a modifier of it); the name is printed ONCE - production prints it twice for the old bootstrap's two screens.
     P-474, A DEPARTURE FROM PRODUCTION on purpose (owner's decision, 2026-10-25): production's chips are 1 day / weekend / 7 days (P-470 ported
     them 1:1); the owner asked for 2 days (Weekend), 5 days and 10 days. Do not put production's three back. The tiers come from
     CardPrices::SHOWN_DAYS (`prices.shown`); the tile takes the same three, with shorter labels. Each chip only when its own rate is above zero; no chip at all - the
     sentence with the phone instead (it used to depend on the day rate, which the row no longer prints). --}}
@php($currency = __('sites.category.currency'))
@php($rates = $product['prices']['shown'] ?? [])
@php($chips = array_filter([2 => __('sites.card.row_weekend'), 5 => __('sites.card.row_five'), 10 => __('sites.card.row_ten')], fn ($label, $day) => ($rates[$day] ?? null) !== null, ARRAY_FILTER_USE_BOTH))
<li>
    <a href="{{ $product['url'] }}">
        @if ($product['image'])
            <x-catalogue.picture :image="$product['image']" :alt="$product['name']" />
        @endif
        <span>{{ $product['name'] }}</span>
    </a>
    <div class="row-offer">
        @if ($product['weight'] !== null)
            <p class="row-weight">{{ __('sites.card.weight') }}: {{ $product['weight'] }}</p>
        @endif
        @if ($chips !== [])
            <div class="tariff tariff--row">
                <table>
                    <tbody>
                        @foreach ($chips as $day => $label)
                            <tr><th scope="row">{{ $label }}</th><td>{{ number_format($rates[$day], 0, '', ' ') }} {{ $currency }}</td></tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @else
            @php($phone = \App\Modules\Sites\Support\ShopContacts::current())
            <p class="row-weight">{{ __('sites.card.row_ask') }} <a href="tel:{{ $phone['e164'] }}">{{ $phone['display'] }}</a>.</p>
        @endif
        @include('sites.prokat.partials.deposit-lines', ['prices' => $product['prices']])
        @include('sites.prokat.partials.sale-price', ['prices' => $product['prices']])
        @if ($product['prices']['used'] !== null)
            <p class="used">{{ __('sites.card.used') }}: {{ number_format($product['prices']['used'], 0, '', ' ') }} {{ $currency }}</p>
        @endif
        <a class="btn" href="{{ $product['url'] }}">{{ __('sites.card.row_choose') }}</a>
        {{-- P-591: the same component the product page and the tile print - the category list is the main listing,
             and «у вибране» has to be where the visitor is choosing. P-595: in the same strip as the tile's, under
             the button that goes to the product - a row has room to say the word, and nothing of it lies over
             anything else. --}}
        <div class="card-lists">
            <x-storefront.list-toggle list="favourites" :product="$product['id']" :active="\App\Modules\Sites\Support\GuestLists::has(\App\Modules\Sites\Support\GuestLists::FAVOURITES, $product['id'])" />
            <x-storefront.list-toggle list="compare" :product="$product['id']" :active="\App\Modules\Sites\Support\GuestLists::has(\App\Modules\Sites\Support\GuestLists::COMPARE, $product['id'])" />
        </div>
    </div>
</li>
