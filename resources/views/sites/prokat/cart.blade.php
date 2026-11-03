{{-- P-341: the rental cart. Variables: $lines (CartPage::lines: id, name, url, image, period, days, weekend,
     quantity, unit, total, depositUnit, deposit), $totals (rent and deposit: two numbers, never added),
     $suggestions (CartPage::suggestions: listing cards), $sale (P-447, SaleCartPage::lines: id, name, url, image, price - used pieces to buy, no dates, no deposit), $saleTotal, $saleTaken, $invalid, $notRentable (P-482: a hand-made request for a thing that is not let out), $quantityInvalid (P-509: the quantity of a line, the one field that request carries), $noSuchPiece (P-507: an id of a variant that is not on this page at all), $datesCorrected (P-387; P-454: the reason the dates were moved, or null), $datesRefused (P-454: the reason they were refused, or null), $cartUrl, $homeUrl, $checkoutUrl. Nothing here reads or shows
     the park (ADR 0010): the same page for gear that is busy and gear that is free. --}}
@extends('sites.prokat.layouts.app', ['title' => __('sites.cart.title'), 'noindex' => true])

@php($currency = __('sites.calculator.currency'))
@php($money = fn ($value) => number_format($value, 0, '', ' ').' '.$currency)

@section('content')
    <h1>{{ __('sites.cart.h1') }}</h1>

    @if ($invalid)
        <p class="cart__invalid" role="alert">{{ __('sites.cart.invalid') }}</p>
    @endif

    @if ($noSuchPiece)
        <p class="cart__invalid" role="alert">{{ __('sites.cart.no_such_piece') }}</p>
    @endif

    @if ($quantityInvalid)
        <p class="cart__invalid" role="alert">{{ __('sites.cart.check_quantity') }}</p>
    @endif

    @if ($variantNeeded)
        <p class="cart__invalid" role="alert">{{ __('sites.cart.variant_needed') }}</p>
    @endif

    @if ($notRentable)
        <p class="cart__invalid" role="alert">{{ __('sites.cart.not_rentable') }}</p>
    @endif

    @if ($datesCorrected)
        <p class="cart__corrected" role="status">{{ __('sites.calculator.'.\App\Modules\Sites\Support\RentalDates::noticeKey($datesCorrected)) }}</p>
    @endif

    @if ($datesRefused)
        <p class="cart__invalid" role="alert">{{ __('sites.calculator.'.$datesRefused) }}</p>
    @endif

    @if ($sharedTaken)
        <p class="cart__corrected" role="status">{{ __('sites.cart.shared_taken') }}</p>
    @endif

    @if ($sharedEmpty)
        <p class="cart__invalid" role="alert">{{ __('sites.cart.shared_empty') }}</p>
    @endif

    {{-- P-614: a quantity the stock brought down since it was asked for. Said out loud, with the names: a number
         that changes by itself and says nothing is the one thing a shop is not forgiven. --}}
    @if ($saleTrimmed !== [])
        <p class="cart__corrected" role="status">{{ __('sites.cart.sale_trimmed', ['names' => implode(', ', $saleTrimmed)]) }}</p>
    @endif

    @if ($saleTaken)
        <p class="cart__sale-taken" role="alert">{{ __('sites.cart.sale_taken') }}</p>
    @endif

    @if ($newTaken)
        <p class="cart__sale-taken" role="alert">{{ __('sites.cart.new_taken') }}</p>
    @endif

    @if ($lines === [] && $sale === [])
        <p class="cart__empty">{{ __('sites.cart.empty') }}</p>
    @endif

    {{-- P-603: the ticks of the cart travel in THIS form. It is empty and stands apart on purpose: the
         lines hold forms of their own (the stepper, «Видалити»), and a form inside a form is not markup -
         so every tick and the button that sends them carry `form="cart-select"` instead. --}}
    @if ($lines !== [] || $sale !== [])
        <form method="post" action="{{ $cartUrl }}select/" id="cart-select" data-cart-select data-word-all="{{ __('sites.cart.take_all') }}" data-word-none="{{ __('sites.cart.take_none') }}">@csrf</form>
    @endif

    @if ($lines !== [])
        {{-- P-601: the rental section is named, as the purchase one has been since P-447. Without it the first
             table stood straight under «Кошик» and read as the whole cart, and the second one, titled «Купівля»,
             looked like an afterthought. --}}
        <h2>{{ __('sites.cart.rent_heading') }}</h2>
        {{-- P-493: FIVE columns, by the owner's own sample from production. The period, the billed days and the
             deposit used to be columns of their own, and the arithmetic of that is measured in the card: eight
             columns came to 908 px inside an 890 px main, so every column stood at min-content and the first one
             was as wide as the photo - the name tore into one word a line. Fewer columns, not a wider one:
             a min-width on the name only moves the overflow sideways (measured too). --}}
        <table class="cart__lines">
            <thead>
                <tr>
                    <th scope="col">{{ __('sites.cart.item') }}</th>
                    <th scope="col">{{ __('sites.cart.unit') }}</th>
                    <th scope="col">{{ __('sites.cart.quantity') }}</th>
                    <th scope="col">{{ __('sites.cart.total') }}</th>
                    <th scope="col"></th>
                </tr>
            </thead>
            <tbody>
                @foreach ($lines as $line)
                    <tr class="cart__line" data-line="{{ $line['id'] }}" data-rent="{{ $line['total'] }}" data-deposit="{{ $line['deposit'] }}">
                        <td class="cart__item">
                            {{-- P-603: inside the item's cell, not a column of its own - the table is the
                                 owner's five (P-493), and a tick belongs to the thing it ticks. --}}
                            <input type="checkbox" class="cart__tick" name="lines[]" value="{{ $line['id'] }}" form="cart-select" @checked($line['ticked']) aria-label="{{ __('sites.cart.take', ['name' => $line['name']]) }}">
                            <a href="{{ $line['url'] }}">
                                @if ($line['image'])
                                    <x-catalogue.picture :image="$line['image']" :alt="$line['name']" />
                                @endif
                                <span class="cart__name">{{ $line['name'] }}</span>
                            </a>
                            {{-- P-494: the variant the visitor chose, written by the same code as the product
                                 page's own list (P-40). A line from before that card has none and prints none. --}}
                            @if ($line['variantLabel'] !== null)
                                <p class="cart__variant">{{ $line['variantLabel'] }}</p>
                            @endif
                            {{-- The facts that used to be three columns. They belong to the thing, so they stand
                                 with it, and the name gets the width back. --}}
                            <dl class="cart__facts">
                                <dt>{{ __('sites.cart.line_days') }}</dt>
                                <dd>{{ $line['days'] }}@if ($line['weekend']) <span class="hint">{{ __('sites.cart.weekend') }}</span>@endif</dd>
                                <dt>{{ __('sites.cart.pickup') }}</dt>
                                <dd>{{ $line['pickup'] }}</dd>
                                <dt>{{ __('sites.cart.hand_back') }}</dt>
                                <dd>{{ $line['return'] }}</dd>
                            </dl>
                        </td>
                        <td class="cart__unit" data-label="{{ __('sites.cart.unit') }}">{{ $money($line['unit']) }}</td>
                        <td data-label="{{ __('sites.cart.quantity') }}">
                            {{-- P-601: the stepper «− N +» is built by cart-quantity.js over THIS form. Without a
                                 script the field and its button are what they always were, and they work (ADR 0033). --}}
                            <form method="post" action="{{ $cartUrl }}update/" class="cart__quantity" data-cart-quantity data-label-less="{{ __('sites.cart.less') }}" data-label-more="{{ __('sites.cart.more') }}" data-label-failed="{{ __('sites.cart.not_changed') }}">
                                @csrf
                                <input type="hidden" name="line" value="{{ $line['id'] }}">
                                <input type="number" name="quantity" min="1" step="1" value="{{ $line['quantity'] }}" required aria-label="{{ __('sites.cart.quantity') }}">
                                <button type="submit">{{ __('sites.cart.update') }}</button>
                            </form>
                        </td>
                        <td class="cart__rent" data-label="{{ __('sites.cart.total') }}">{{ $money($line['total']) }}</td>
                        <td>
                            {{-- ADR 0040: a secondary action is quiet - a small text button, not a filled one. The
                                 only filled thing on the screen is «Оформити заявку». --}}
                            <form method="post" action="{{ $cartUrl }}remove/" data-label-failed="{{ __('sites.cart.not_removed') }}">
                                @csrf
                                <input type="hidden" name="line" value="{{ $line['id'] }}">
                                <button type="submit" class="cart__remove">{{ __('sites.cart.remove') }}</button>
                            </form>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>

        {{-- Two different sums on purpose: the customer pays the rent and leaves the deposit, which comes back. --}}
        <dl class="cart__totals">
            <dt>{{ __('sites.cart.rent_total') }}</dt>
            <dd class="cart__rent-total"><strong>{{ $money($totals['rent']) }}</strong></dd>
        </dl>

        {{-- P-493: the deposit is not a column any more - it is a strip under the table, on the whole width, for
             the WHOLE cart. Measured in the card: the three-line deposit inside a column made the table 1 242 px
             and pushed the page 162 px sideways, and letting it wrap broke the documents mid-phrase. The words
             are the one component's (P-492); the note stays, because it answers a real question. --}}
        <div class="cart__strip">
            <x-storefront.deposit :sum="$totals['deposit']" :label="__('sites.cart.deposit_total')" lines class="cart__strip-deposit" />
            <p class="cart__strip-note">{{ __('sites.cart.deposit_note') }}</p>
        </div>
    @endif

    {{-- P-447: used pieces to buy. Apart from the rental table because they have none of its columns: no period, no days, no quantity (a piece is one), no deposit. --}}
    @if ($sale !== [])
        <h2>{{ __($saleKind === 'used' ? 'sites.cart.sale_heading' : 'sites.cart.sale_heading_'.$saleKind) }}</h2>
        {{-- P-614: a quantity and a sum of its own, because a NEW thing is stock and a visitor may want three of
             it. A used piece keeps «1 шт» in that cell and no stepper: there is one of it, and a control that
             offered two would be offering something the shop has not got. --}}
        <table class="cart__sale">
            <thead>
                <tr>
                    <th scope="col">{{ __('sites.cart.item') }}</th>
                    <th scope="col">{{ __('sites.cart.sale_price') }}</th>
                    <th scope="col">{{ __('sites.cart.quantity') }}</th>
                    <th scope="col">{{ __('sites.cart.total') }}</th>
                    <th scope="col"></th>
                </tr>
            </thead>
            <tbody>
                @foreach ($sale as $piece)
                    <tr class="cart__sale-line" data-piece="{{ $piece['id'] }}" data-price="{{ $piece['price'] }}">
                        <td>
                            <input type="checkbox" class="cart__tick" name="pieces[]" value="{{ $piece['id'] }}" form="cart-select" @checked($piece['ticked']) aria-label="{{ __('sites.cart.take', ['name' => $piece['name']]) }}">
                            <a href="{{ $piece['url'] }}">
                                @if ($piece['image'])
                                    <x-catalogue.picture :image="$piece['image']" :alt="$piece['name']" />
                                @endif
                                <span>{{ $piece['name'] }}</span>
                            </a>
                        </td>
                        <td class="cart__sale-price" data-label="{{ __('sites.cart.sale_price') }}">{{ $money($piece['price']) }}</td>
                        <td data-label="{{ __('sites.cart.quantity') }}">
                            @if ($piece['new'] && $piece['limit'] > 1)
                                <form method="post" action="{{ $cartUrl }}update/" class="cart__quantity" data-cart-quantity data-limit="{{ $piece['limit'] }}" data-label-less="{{ __('sites.cart.less') }}" data-label-more="{{ __('sites.cart.more') }}" data-label-failed="{{ __('sites.cart.not_changed') }}">
                                    @csrf
                                    <input type="hidden" name="piece" value="{{ $piece['id'] }}">
                                    <input type="number" name="quantity" min="1" max="{{ $piece['limit'] }}" step="1" value="{{ $piece['quantity'] }}" required aria-label="{{ __('sites.cart.quantity') }}">
                                    <button type="submit">{{ __('sites.cart.update') }}</button>
                                </form>
                            @else
                                {{ $piece['quantity'] }}
                            @endif
                        </td>
                        <td class="cart__sale-sum" data-label="{{ __('sites.cart.total') }}">{{ $money($piece['total']) }}</td>
                        <td>
                            <form method="post" action="{{ $cartUrl }}unbuy/" data-label-failed="{{ __('sites.cart.not_removed') }}">
                                @csrf
                                <input type="hidden" name="piece" value="{{ $piece['id'] }}">
                                <button type="submit" class="cart__remove">{{ __('sites.cart.remove') }}</button>
                            </form>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
        <dl class="cart__totals">
            <dt>{{ __('sites.cart.sale_total') }}</dt>
            <dd class="cart__sale-total"><strong>{{ $money($saleTotal) }}</strong></dd>
        </dl>
    @endif

    {{-- P-604: the set as a link. It is PRINTED, not made by a script: a visitor without JavaScript can
         still read it off the page and send it. The script only adds «Скопіювати». The link carries ids,
         dates and quantities - nothing a person could be recognised by. --}}
    @if ($lines !== [] || $sale !== [])
        {{-- P-615: the words of the sheet travel in attributes, as the copy button's already did - the script
             writes no Ukrainian of its own (uk/ru live in lang/, ADR 0005). --}}
        <details class="cart__share" data-cart-share data-word-copy="{{ __('sites.cart.share_copy') }}" data-word-copied="{{ __('sites.cart.share_copied') }}" data-word-share="{{ __('sites.cart.share_now') }}" data-word-title="{{ __('sites.cart.share_title') }}">
            <summary>{{ __('sites.cart.share') }}</summary>
            <p class="hint">{{ __('sites.cart.share_hint') }}</p>
            <input type="text" readonly value="{{ $shareUrl }}" aria-label="{{ __('sites.cart.share') }}" data-cart-share-link>
        </details>
    @endif

    @if ($lines !== [] || $sale !== [])
        {{-- P-342 / P-603: the way on. It was a link to the checkout and is now the SUBMIT of the ticks:
             the choice has to reach the server before the first step, or the three steps would price a cart
             the visitor did not ask for. The checkout makes a request, not a booking. --}}
        @php($takes = count(array_filter($lines, fn ($line) => $line['ticked'])) + count(array_filter($sale, fn ($piece) => $piece['ticked'])))
        <p class="cart__checkout">
            <button type="submit" form="cart-select" data-cart-checkout @disabled($takes === 0)>{{ __('sites.cart.checkout') }} <span data-cart-takes>({{ $takes }})</span></button>
        </p>
    @endif

    <p><a href="{{ $homeUrl }}">{{ __('sites.cart.continue') }}</a></p>

    {{-- P-603: the ticks - «вибрати все», the count in the button, and the choice kept across a reload.
         P-604: and «Скопіювати» beside the link. --}}
    @if ($lines !== [] || $sale !== [])
        {{-- P-612: cart-numbers.js stands FIRST and is `defer` like the rest, so document order is the order
             they run in: the two scripts that change the cart on the spot both ask it where the server's
             numbers go, and neither works without it (each checks and stands down). --}}
        <script src="/js/cart-numbers.js?v={{ filemtime(public_path('js/cart-numbers.js')) }}" defer></script>
        <script src="/js/cart-select.js?v={{ filemtime(public_path('js/cart-select.js')) }}" defer></script>
        <script src="/js/cart-share.js?v={{ filemtime(public_path('js/cart-share.js')) }}" defer></script>
        <script src="/js/cart-remove.js?v={{ filemtime(public_path('js/cart-remove.js')) }}" defer></script>
    @endif

    {{-- P-601: the stepper. Deferred, and in the page rather than the frame, as gallery.js is: only the cart
         needs it, and a page that never runs it keeps the field and the button it always had (ADR 0033). --}}
    {{-- P-614: the purchase half has steppers of its own now, so the file is wanted whenever EITHER half has a
         line - a cart holding one new thing and no rental at all still needs it. --}}
    @if ($lines !== [] || $sale !== [])
        <script src="/js/cart-quantity.js?v={{ filemtime(public_path('js/cart-quantity.js')) }}" defer></script>
    @endif

    {{-- ADR 0010: shown whenever the cart's products have products tied to them by hand - a fact of the data, never of the park. --}}
    @if ($suggestions !== [])
        <section class="related cart__suggestions">
            <h2>{{ __('sites.cart.suggestions') }}</h2>
            <ul class="products">
                @foreach ($suggestions as $product)
                    @include('sites.prokat.partials.product-card', ['product' => $product])
                @endforeach
            </ul>
        </section>
    @endif
@endsection
