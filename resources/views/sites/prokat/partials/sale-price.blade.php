{{-- P-478: the price of a thing that is SOLD, not rented (`is_rentable` = 0: the gas cylinders). $prices: CardPrices::of - `sale` is the price of the
     main variant, whole hryvnias, null for a rentable thing (then nothing is printed). The label is the bare "Ціна": the name of such a thing already
     starts with "Купити", and "Купити Tramp ... : 361 грн" would say it twice; the other label of the storefront, `sites.category.price`, is
     "Купити" itself. The deposit is not printed for such a thing at all - CardPrices gives it null. --}}
@if (($prices['sale'] ?? null) !== null)
    <p class="sale">{{ __('sites.card.sale') }}: {{ number_format($prices['sale'], 0, '', ' ') }} {{ __('sites.category.currency') }}</p>
@endif
