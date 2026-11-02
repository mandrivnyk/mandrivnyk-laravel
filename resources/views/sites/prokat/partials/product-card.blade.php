{{-- P-305, P-327: one product in a listing. $product: name, url, image (CatalogueImage or null), prices
     (CardPrices::of: shown by day or null, deposit, used - whole hryvnias, each null when absent). The
     card tells what a person pays: the rates first (P-474, a departure from legacy's four by the owner's decision of 2026-10-25: days 2, 5 and 10, CardPrices::SHOWN_DAYS; the labels name the unit - "za 2* dni", "za 5 dniv", "za 10 dniv" - because "za 5" beside a price read as five PIECES, the owner's reopening of 2026-10-26), then the
     deposit with its alternative of documents, then the used price when there is one.
     P-477: the deposit is written by `partials/deposit-lines`, the same three lines with sums as a row's. --}}
@php($currency = __('sites.category.currency'))
{{-- P-590: on a guest-list page the card carries the button that takes the thing off the list. `removeFrom` is the
     list's name and is given only there, so a category, a tag and the search print the card exactly as before.
     The button is the script's (public/js/guest-lists.js): the cookie lives in the browser, and the server never
     writes it - so without a script there is nothing here to press, and the page is still the list. --}}
@php($removeFrom = $removeFrom ?? null)
<li{!! $removeFrom ? ' data-list-item="'.$product['id'].'"' : '' !!}>
    {{-- P-595: the buttons have a STRIP of their own at the top of the card, in the normal flow. They used to be
         pinned to the card's top-right corner, where they lay over the heading - and both at the same point, so the
         second lay over the first as well. A strip costs one row of its own and takes nothing from the title; the
         title then has the card's whole width, whatever the buttons are. --}}
    <div class="card-lists">
        @if ($removeFrom)
            <button type="button" class="list-remove" data-list-remove="{{ $removeFrom }}" data-product="{{ $product['id'] }}" aria-label="{{ __('sites.lists.remove') }}" hidden>&times;</button>
        @else
            {{-- P-591: the same button as the product page's, from the same component. Not on a list page: there the
                 card already carries the one that takes it off, and two buttons about one list on one card is a trap. --}}
            <x-storefront.list-toggle list="favourites" :product="$product['id']" :active="\App\Modules\Sites\Support\GuestLists::has(\App\Modules\Sites\Support\GuestLists::FAVOURITES, $product['id'])" />
            <x-storefront.list-toggle list="compare" :product="$product['id']" :active="\App\Modules\Sites\Support\GuestLists::has(\App\Modules\Sites\Support\GuestLists::COMPARE, $product['id'])" />
        @endif
    </div>
    <a href="{{ $product['url'] }}">
        @if ($product['image'])
            <x-catalogue.picture :image="$product['image']" :alt="$product['name']" />
        @endif
        <span>{{ $product['name'] }}</span>
    </a>
    @php($shown = array_filter($product['prices']['shown'] ?? [], fn ($rate) => $rate !== null))
    @if ($shown !== [])
        <div class="rent-prices">
            <p>{{ __('sites.card.rent') }}:</p>
            <dl>
                @foreach ($product['prices']['shown'] as $day => $rate)
                    <dt{!! $day === 2 ? ' title="'.e(__('sites.price_table.weekend_note')).'"' : '' !!}>{{ trans_choice('sites.card.days', $day, ['count' => $day.($day === 2 ? '*' : '')]) }}</dt>
                    <dd>{{ $rate === null ? '—' : number_format($rate, 0, '', ' ').' '.$currency }}</dd>
                @endforeach
            </dl>
        </div>
    @endif
    @include('sites.prokat.partials.deposit-lines', ['prices' => $product['prices']])
    @include('sites.prokat.partials.sale-price', ['prices' => $product['prices']])
    @if ($product['prices']['used'] !== null)
        <p class="used">{{ __('sites.card.used') }}: {{ number_format($product['prices']['used'], 0, '', ' ') }} {{ $currency }}</p>
    @endif
</li>
