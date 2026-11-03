{{-- P-622: the SAME row, wearing the owner's theme (docs/design/category-kit). What the kit draws, ours
     already was: the photo, the name, the weight, the three tariffs 2/5/10 (P-474 - the owner's own three,
     not production's), the deposit in the one component's words (P-464), the used price, and the two
     buttons of the lists. Two things of the kit are NOT taken: its `buy_url`, because a purchase names a
     variant and a GET must not fill a cart, and its `mandrivnyk:product-action` event, because ours is not
     a demo - the buttons already post to our own API with CSRF and carry the real state from the server
     (P-591, P-599), which is what that event exists to ask somebody to write.

     And the kit's class names that would LAY THE ROW OUT are not taken either, which is the finding of this
     card. `.ct-product` is a two-column grid with a margin of its own, `.ct-tariffs` a three-column grid
     where ours is a table; put on top of a row that is already a horizontal card they are a second layout
     fighting the first, and Chrome said so in six measurements at once (the picture beside the name, the
     three chips in one line, the height of a row without a photo). Ours was measured in a browser when it
     was built - P-470, P-474, P-595 - and it draws what the kit draws. What IS taken is what the kit adds:
     «Купити» beside the used price, and the theme's buttons.

     P-470: one product as a ROW of a category list, as production writes it (`prokat-products.hub.html` and its `hub-offer.html`):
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
        <div class="ct-product-actions">
            <a class="btn sn-button" href="{{ $product['url'] }}">{{ __('sites.card.row_choose') }}</a>
            {{-- P-622: «Купити б/в» leads to the product page and nowhere else. The kit has a `buy_url` that
                 buys; ours cannot, and should not: a purchase names a VARIANT (P-507), the page is where the
                 visitor picks one, and a GET that filled the cart would do it from a crawler too. --}}
            @if ($product['prices']['used'] !== null)
                <div class="ct-sale">
                    <strong class="used">{{ __('sites.card.used') }}: {{ number_format($product['prices']['used'], 0, '', ' ') }} {{ $currency }}</strong>
                    <a class="btn sn-button sn-outline sn-small" href="{{ $product['url'] }}">{{ __('sites.solar.buy') }}</a>
                </div>
            @endif
        </div>
        {{-- P-591: the same component the product page and the tile print - the category list is the main listing,
             and «у вибране» has to be where the visitor is choosing. P-595: in the same strip as the tile's, under
             the button that goes to the product - a row has room to say the word, and nothing of it lies over
             anything else. --}}
        <div class="card-lists ct-personal-actions">
            <x-storefront.list-toggle list="favourites" :product="$product['id']" :active="\App\Modules\Sites\Support\GuestLists::has(\App\Modules\Sites\Support\GuestLists::FAVOURITES, $product['id'])" />
            <x-storefront.list-toggle list="compare" :product="$product['id']" :active="\App\Modules\Sites\Support\GuestLists::has(\App\Modules\Sites\Support\GuestLists::COMPARE, $product['id'])" />
        </div>
    </div>
</li>
