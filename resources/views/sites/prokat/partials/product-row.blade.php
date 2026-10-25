{{-- P-470: one product as a ROW of a category list, as production writes it (`prokat-products.hub.html` and its `hub-offer.html`):
     the name and the picture, then the weight, the rental chips and a button to the product. $product: ProductCards::of - name, url, image,
     weight (ProductWeight: text or null), prices (CardPrices::of + deposit_part).
     Not the tile: `partials/product-card` is shared by six pages and stays what it is. The chips are the product page's own `.tariff` cells
     (one rule, `.tariff--row` is a modifier of it); the name is printed ONCE - production prints it twice for the old bootstrap's two screens.
     Chips as in production: the day when its rate is above zero; the weekend and the week each only when theirs is. No day rate, no chips at
     all - the sentence with the phone instead. The 14-day rate is not on the row. --}}
@php($currency = __('sites.category.currency'))
@php($rates = $product['prices']['rates'] ?? [])
@php($chips = ($rates[1] ?? null) ? array_filter([1 => __('sites.card.row_day'), 2 => __('sites.card.row_weekend'), 7 => __('sites.card.row_week')], fn ($label, $day) => ($rates[$day] ?? null) !== null, ARRAY_FILTER_USE_BOTH) : [])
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
        @if ($product['prices']['deposit'] !== null)
            @if ($product['prices']['deposit_part'] !== null)
                <p class="deposit">{{ __('sites.calculator.deposit') }}: {{ number_format($product['prices']['deposit'], 0, '', ' ') }} {{ $currency }} {{ __('sites.calculator.or') }} {{ __('sites.card.license') }} + {{ number_format($product['prices']['deposit_part'], 0, '', ' ') }} {{ $currency }} {{ __('sites.calculator.or') }} {{ __('sites.card.passport') }} + {{ number_format($product['prices']['deposit_part'], 0, '', ' ') }} {{ $currency }}</p>
            @else
                <p class="deposit">{{ __('sites.card.deposit') }}: {{ number_format($product['prices']['deposit'], 0, '', ' ') }} {{ $currency }}</p>
            @endif
        @endif
        @if ($product['prices']['used'] !== null)
            <p class="used">{{ __('sites.card.used') }}: {{ number_format($product['prices']['used'], 0, '', ' ') }} {{ $currency }}</p>
        @endif
        <a class="btn" href="{{ $product['url'] }}">{{ __('sites.card.row_choose') }}</a>
    </div>
</li>
