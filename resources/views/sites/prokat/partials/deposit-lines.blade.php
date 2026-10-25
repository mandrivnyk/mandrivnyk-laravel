{{-- P-477: THE one place that writes a deposit on a list - a row of a category (`product-row`) and a tile (`product-card`: the home page,
     the sliders, the cart's suggestions, a search, a tag) include this and nothing else prints it. The owner's wording (2026-10-25), three lines with the
     sums, the short document names of the lists:
         Застава (або): 5 900 грн
         - вод. посв. + 2 950 грн
         - закорд. паспорт (біом.) + 2 950 грн
     A DEPARTURE FROM PRODUCTION, on purpose: production writes this one line with the sums on a category and a search and three lines with
     "+ гроші" on the home page; the word "гроші" is gone from the storefront. The product page keeps its own one line (it matches production).
     $prices: CardPrices::of + deposit_part (ProductCards::pricesOf). A deposit with no share (zero) is the bare sum. --}}
@php($currency = __('sites.category.currency'))
@if ($prices['deposit'] !== null)
    @if ($prices['deposit_part'] !== null)
        <p class="deposit">{{ __('sites.card.deposit') }}: {{ number_format($prices['deposit'], 0, '', ' ') }} {{ $currency }}<br>
        - {{ __('sites.card.license') }} + {{ number_format($prices['deposit_part'], 0, '', ' ') }} {{ $currency }}<br>
        - {{ __('sites.card.passport') }} + {{ number_format($prices['deposit_part'], 0, '', ' ') }} {{ $currency }}</p>
    @else
        <p class="deposit">{{ __('sites.card.deposit') }}: {{ number_format($prices['deposit'], 0, '', ' ') }} {{ $currency }}</p>
    @endif
@endif
