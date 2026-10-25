{{-- P-305, P-327: one product in a listing. $product: name, url, image (CatalogueImage or null), prices
     (CardPrices::of: rates by day or null, deposit, used - whole hryvnias, each null when absent). The
     card tells what a person pays: the daily rates first (legacy's four, days 1, 2, 7 and 14), then the
     deposit with its alternative of documents, then the used price when there is one.
     P-467: the deposit is written in one of two ways, as production writes it, and the caller says which with
     `$depositAs` ('words' when it is not given): 'sum' is the list of a category, a search and a tag - production's
     list view prints the money (`Застава: 3700 грн АБО вод. посв. + 1850 грн АБО …`); 'words' is the grid and the
     slider - the home page, the two sliders of a product, the cart's suggestions - where production prints
     `Застава (або): 3700 грн / - вод. посв. + гроші`. The number is the same in both. --}}
@php($currency = __('sites.category.currency'))
@php($depositAs = $depositAs ?? 'words')
<li>
    <a href="{{ $product['url'] }}">
        @if ($product['image'])
            <x-catalogue.picture :image="$product['image']" :alt="$product['name']" />
        @endif
        <span>{{ $product['name'] }}</span>
    </a>
    @if ($product['prices']['rates'] !== null)
        <div class="rent-prices">
            <p>{{ __('sites.card.rent') }}:</p>
            <dl>
                @foreach ($product['prices']['rates'] as $day => $rate)
                    <dt{!! $day === 2 ? ' title="'.e(__('sites.price_table.weekend_note')).'"' : '' !!}>{{ $day === 1 ? __('sites.card.day') : __('sites.card.days', ['count' => $day]).($day === 2 ? '*' : '') }}</dt>
                    <dd>{{ $rate === null ? '—' : number_format($rate, 0, '', ' ').' '.$currency }}</dd>
                @endforeach
            </dl>
        </div>
    @endif
    @if ($product['prices']['deposit'] !== null)
        @if ($depositAs === 'sum' && $product['prices']['deposit_part'] !== null)
            <p class="deposit">{{ __('sites.calculator.deposit') }}: {{ number_format($product['prices']['deposit'], 0, '', ' ') }} {{ $currency }} {{ __('sites.calculator.or') }} {{ __('sites.card.license') }} + {{ number_format($product['prices']['deposit_part'], 0, '', ' ') }} {{ $currency }} {{ __('sites.calculator.or') }} {{ __('sites.card.passport') }} + {{ number_format($product['prices']['deposit_part'], 0, '', ' ') }} {{ $currency }}</p>
        @else
            <p class="deposit">{{ __('sites.card.deposit') }}: {{ number_format($product['prices']['deposit'], 0, '', ' ') }} {{ $currency }}<br>
            - {{ __('sites.card.license') }} {{ __('sites.card.plus_money') }}<br>
            - {{ __('sites.card.passport') }} {{ __('sites.card.plus_money') }}</p>
        @endif
    @endif
    @if ($product['prices']['used'] !== null)
        <p class="used">{{ __('sites.card.used') }}: {{ number_format($product['prices']['used'], 0, '', ' ') }} {{ $currency }}</p>
    @endif
</li>
