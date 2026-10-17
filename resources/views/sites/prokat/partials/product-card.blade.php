{{-- P-305, P-327: one product in a listing. $product: name, url, image (CatalogueImage or null), prices
     (CardPrices::of: rates by day or null, deposit, used - whole hryvnias, each null when absent). The
     card tells what a person pays: the daily rates first (legacy's four, days 1, 2, 7 and 14), then the
     deposit with its alternative of documents, then the used price when there is one. --}}
@php($currency = __('sites.category.currency'))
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
        <p class="deposit">{{ __('sites.card.deposit') }}: {{ number_format($product['prices']['deposit'], 0, '', ' ') }} {{ $currency }}<br>
            - {{ __('sites.card.license') }}<br>
            - {{ __('sites.card.passport') }}</p>
    @endif
    @if ($product['prices']['used'] !== null)
        <p class="used">{{ __('sites.card.used') }}: {{ number_format($product['prices']['used'], 0, '', ' ') }} {{ $currency }}</p>
    @endif
</li>
