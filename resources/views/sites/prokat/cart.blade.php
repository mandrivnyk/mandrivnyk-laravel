{{-- P-341 / P-618: the rental cart, in the owner's design (docs/design/cart-kit).

     Variables: $lines (CartPage::lines: id, name, url, image, days, weekend, quantity, unit, total,
     depositUnit, deposit, variantLabel, pickup, return, ticked), $totals (rent and deposit: two numbers,
     never added), $suggestions, $sale (SaleCartPage::lines: id, new, name, url, image, price, quantity,
     limit, total, ticked), $saleTotal, $saleKind, $saleTrimmed, the flashed flags, $shareUrl, $cartUrl,
     $homeUrl, $checkoutUrl. Nothing here reads or shows the park (ADR 0010): the same page for gear that
     is busy and gear that is free.

     P-618, what was taken from the kit and what was not. TAKEN: the look and the shape of the body - the
     `.mc` cards, the section counters, «Застава — окремо», the summary at the right of a desktop and the
     sticky panel at the foot of a phone. NOT taken: its `<html>/<head>/<body>` and its own header (ours
     already matches the design - P-613, P-617), and its `cart.js`, which multiplies price by quantity and
     scales the deposit IN THE BROWSER. Our numbers are the server's: the rent of a line comes from the
     tariff (three days are not three times one day, P-340/P-508) and the deposit is a SENTENCE, not a
     number (P-464). The kit's own README says the same thing about its POST contract: it is a demo until a
     backend implements it, and ours is implemented differently - per-line forms, which is also what keeps
     the page working with no JavaScript at all (ADR 0033).
--}}
{{-- P-626: the cart moves into the SOLAR frame - the same header, the same column beside the page and the
     same footer as the home (P-619), the category (P-620) and the product (P-623). The body of the page -
     the `.mc` cards, the sections, the summary, the panel at the foot of a phone - is the owner's own cart
     kit and stays; what this card adds is the frame around it and the two things his new kit draws
     differently (the short labels of a card, and «one of it» where a quantity cannot change). --}}
@extends('sites.prokat.layouts.solar', ['title' => __('sites.cart.title'), 'noindex' => true])

@section('theme', 'ct sc')

@section('aside')
    {{-- The cart stands in no category, so the column opens nothing and simply shows the way round. --}}
    @php
        $menu = \App\Modules\Sites\Support\StorefrontMenu::for(app()->getLocale(), null);
    @endphp
    @include('sites.prokat.partials.solar.catalogue')
@endsection

@php($currency = __('sites.calculator.currency'))
@php($money = fn ($value) => number_format($value, 0, '', ' ').' '.$currency)
@php($takes = count(array_filter($lines, fn ($line) => $line['ticked'])) + count(array_filter($sale, fn ($piece) => $piece['ticked'])))
@php($payable = $totals['rent'] + $saleTotal)

@section('content')
{{-- P-627: the words and the address the script needs to print the SAME «Товар видалено · Повернути»
     strip the server prints without one. They travel as data, in the page's language, because this file
     writes no Ukrainian into JavaScript (ADR 0005). --}}
<div class="mc" data-cart
     data-undo-url="{{ $cartUrl }}restore/"
     data-undo-removed="{{ __('sites.cart.removed') }}"
     data-undo-word="{{ __('sites.cart.undo') }}">
    <div class="mc-title">
        <h1>{{ __('sites.cart.h1') }}</h1>
        @if ($lines !== [] || $sale !== [])
            <span class="mc-badge">{{ __('sites.cart.positions') }}: <b data-cart-positions>{{ count($lines) + count($sale) }}</b></span>
        @endif
    </div>

    {{-- P-627: «Товар видалено · Повернути» instead of a window asking «are you sure». The difference is not
         decoration: a confirmation stops EVERY removal to guard against the rare wrong one, and an undo
         stops none and mends that one. It is a FORM, so it works with no script at all; the script shows
         the same strip without a page change, and the token is spent either way. --}}
    @if (session('cart_undo'))
        <form class="cart__undo" method="post" action="{{ $cartUrl }}restore/" role="status" data-cart-undo>
            @csrf
            <input type="hidden" name="undo" value="{{ session('cart_undo') }}">
            <span>{{ __('sites.cart.removed') }}</span>
            <button type="submit">{{ __('sites.cart.undo') }}</button>
        </form>
    @endif

    @if (session('cart_not_restored'))
        <p class="cart__invalid" role="alert">{{ __('sites.cart.not_restored') }}</p>
    @endif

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

        <div class="mc-layout">
            <div>
                @if ($lines !== [])
                    <section class="mc-section">
                        <div class="mc-section-title">
                            <h2>{{ __('sites.cart.rent_heading') }}</h2>
                            <span>{{ __('sites.cart.positions') }}: <b>{{ count($lines) }}</b></span>
                        </div>

                        @foreach ($lines as $line)
                            <article class="mc-item cart__line" data-line="{{ $line['id'] }}">
                                <div class="mc-product">
                                    {{-- P-603: the tick belongs to the thing it ticks, and travels in the form above. --}}
                                    <input type="checkbox" class="cart__tick" name="lines[]" value="{{ $line['id'] }}" form="cart-select" @checked($line['ticked']) aria-label="{{ __('sites.cart.take', ['name' => $line['name']]) }}">
                                    <a class="mc-photo" href="{{ $line['url'] }}">
                                        @if ($line['image'])
                                            <x-catalogue.picture :image="$line['image']" :alt="$line['name']" />
                                        @endif
                                    </a>
                                    <div class="mc-product-info">
                                        <h3><a href="{{ $line['url'] }}"><span class="cart__name">{{ $line['name'] }}</span></a></h3>
                                        {{-- P-626 (the owner's new cart kit, point 4): a SHORT word for what this line is,
                                             beside the name and not inside it. A card of the cart answers three questions -
                                             what it is, in what way it is taken, and which one of it - and until now the
                                             second answer had to be read out of the section heading above. --}}
                                        <p class="cart__badge">{{ __('sites.cart.badge_rent') }}</p>
                                        {{-- P-494: the variant the visitor chose, written by the same code as the product page's own list (P-40). --}}
                                        @if ($line['variantLabel'] !== null)
                                            <p class="cart__variant">{{ $line['variantLabel'] }}</p>
                                        @endif
                                    </div>
                                    <form method="post" action="{{ $cartUrl }}remove/" data-label-failed="{{ __('sites.cart.not_removed') }}">
                                        @csrf
                                        <input type="hidden" name="line" value="{{ $line['id'] }}">
                                        <button type="submit" class="mc-remove cart__remove" aria-label="{{ __('sites.cart.remove') }}: {{ $line['name'] }}"></button>
                                    </form>
                                </div>

                                <div class="mc-dates">
                                    <dl>
                                        <div><dt>{{ __('sites.cart.pickup') }}</dt><dd>{{ $line['pickup'] }}</dd></div>
                                        <div><dt>{{ __('sites.cart.hand_back') }}</dt><dd>{{ $line['return'] }}</dd></div>
                                    </dl>
                                    <div class="mc-days"><b>{{ __('sites.cart.days', ['count' => $line['days']]) }}</b>@if ($line['weekend'])<span class="hint">{{ __('sites.cart.weekend') }}</span>@endif</div>
                                </div>

                                {{-- P-628 (the owner's usability note of 03.11): the dates are changed HERE, in the
                                     card, and not on another page. A `<details>` opens the editor and carries its own
                                     `aria-expanded` - no script is needed for that, and none is needed for the change
                                     either: the form posts, the server judges the dates by the shop's calendar
                                     (P-387/P-454), prices the new period from the tariff (P-508 - three days are not
                                     three times one day) and the page comes back with the new numbers. The script
                                     only spares the page change.

                                     Nothing here asks whether the thing is free on the new days: the storefront says
                                     nothing about the park (ADR 0010), and adding to the cart never asked either. --}}
                                <details class="cart__dates">
                                    <summary>{{ __('sites.cart.change_dates') }}</summary>
                                    <form method="post" action="{{ $cartUrl }}dates/" data-cart-dates>
                                        @csrf
                                        <input type="hidden" name="line" value="{{ $line['id'] }}">
                                        {{-- P-629: the name of the field stands in the field while it is empty (here it rarely is - a line of the cart already has its dates). --}}
                                        <label>{{ __('sites.cart.pickup') }}
                                            <x-storefront.date-input name="from" :value="$line['fromDate']" :min="\App\Modules\Sites\Support\RentalDates::earliest()" required :placeholder="__('sites.cart.pickup')" />
                                        </label>
                                        <label>{{ __('sites.cart.hand_back') }}
                                            <x-storefront.date-input name="to" :value="$line['toDate']" :min="\App\Modules\Sites\Support\RentalDates::earliest()" required :placeholder="__('sites.cart.hand_back')" />
                                        </label>
                                        <button type="submit" class="btn">{{ __('sites.cart.apply_dates') }}</button>
                                    </form>
                                </details>

                                <div class="mc-price-row">
                                    <span><b class="cart__unit">{{ $money($line['unit']) }}</b><small>{{ __('sites.cart.per_item_period') }}</small></span>
                                    {{-- P-601: the stepper «− N +» is built by cart-quantity.js over THIS form. Without a
                                         script the field and its button are what they always were, and they work (ADR 0033). --}}
                                    <form method="post" action="{{ $cartUrl }}update/" class="cart__quantity" data-cart-quantity data-label-less="{{ __('sites.cart.less') }}" data-label-more="{{ __('sites.cart.more') }}" data-label-failed="{{ __('sites.cart.not_changed') }}">
                                        @csrf
                                        <input type="hidden" name="line" value="{{ $line['id'] }}">
                                        <input type="number" name="quantity" min="1" step="1" value="{{ $line['quantity'] }}" required aria-label="{{ __('sites.cart.quantity') }}">
                                        <button type="submit">{{ __('sites.cart.update') }}</button>
                                    </form>
                                </div>

                                <div class="mc-line-total"><span>{{ __('sites.cart.total') }}:</span><strong class="cart__rent">{{ $money($line['total']) }}</strong></div>
                            </article>
                        @endforeach

                        <div class="mc-subtotal">
                            <span>{{ __('sites.cart.rent_total') }}</span>
                            <strong class="cart__rent-total">{{ $money($totals['rent']) }}</strong>
                            @if ($takes === 0)<small>{{ __('sites.cart.nothing_chosen') }}</small>@endif
                        </div>

                        {{-- P-493/P-464: the deposit is a strip of its own under the lines, for the WHOLE cart, and its
                             words are the one component's - never a number this page works out. --}}
                        <aside class="mc-deposit cart__strip">
                            <h3>{{ __('sites.cart.deposit_apart') }}</h3>
                            <x-storefront.deposit :sum="$totals['deposit']" :label="__('sites.cart.deposit_total')" lines class="cart__strip-deposit" />
                            <small class="cart__strip-note">{{ __('sites.cart.deposit_note') }}</small>
                        </aside>
                    </section>
                @endif

                {{-- P-447: pieces to buy. A section of its own because they have none of the rental's facts: no
                     period, no days, no deposit. P-614: a NEW thing has a stock, so it has a quantity too. --}}
                @if ($sale !== [])
                    <section class="mc-section">
                        <div class="mc-section-title">
                            <h2>{{ __($saleKind === 'used' ? 'sites.cart.sale_heading' : 'sites.cart.sale_heading_'.$saleKind) }}</h2>
                            <span>{{ __('sites.cart.positions') }}: <b>{{ count($sale) }}</b></span>
                        </div>

                        @foreach ($sale as $piece)
                            <article class="mc-item cart__sale-line" data-piece="{{ $piece['id'] }}">
                                <div class="mc-product">
                                    <input type="checkbox" class="cart__tick" name="pieces[]" value="{{ $piece['id'] }}" form="cart-select" @checked($piece['ticked']) aria-label="{{ __('sites.cart.take', ['name' => $piece['name']]) }}">
                                    <a class="mc-photo" href="{{ $piece['url'] }}">
                                        @if ($piece['image'])
                                            <x-catalogue.picture :image="$piece['image']" :alt="$piece['name']" />
                                        @endif
                                    </a>
                                    <div class="mc-product-info">
                                        <h3><a href="{{ $piece['url'] }}"><span class="cart__name">{{ $piece['name'] }}</span></a></h3>
                                        {{-- P-626, point 4: «Новий» or «Б/в» as a word of its own. It is the one thing that
                                             changes what a line MEANS - a used piece is that very piece and there is one of
                                             it - and it used to live only in the long name. --}}
                                        <p class="cart__badge">{{ $piece['new'] ? __('sites.cart.badge_new') : __('sites.cart.badge_used') }}</p>
                                    </div>
                                    <form method="post" action="{{ $cartUrl }}unbuy/" data-label-failed="{{ __('sites.cart.not_removed') }}">
                                        @csrf
                                        <input type="hidden" name="piece" value="{{ $piece['id'] }}">
                                        <button type="submit" class="mc-remove cart__remove" aria-label="{{ __('sites.cart.remove') }}: {{ $piece['name'] }}"></button>
                                    </form>
                                </div>

                                <div class="mc-price-row">
                                    <span><b class="cart__sale-price">{{ $money($piece['price']) }}</b><small>{{ __('sites.cart.per_item') }}</small></span>
                                    @if ($piece['new'] && $piece['limit'] > 1)
                                        <form method="post" action="{{ $cartUrl }}update/" class="cart__quantity" data-cart-quantity data-limit="{{ $piece['limit'] }}" data-label-less="{{ __('sites.cart.less') }}" data-label-more="{{ __('sites.cart.more') }}" data-label-failed="{{ __('sites.cart.not_changed') }}">
                                            @csrf
                                            <input type="hidden" name="piece" value="{{ $piece['id'] }}">
                                            <input type="number" name="quantity" min="1" max="{{ $piece['limit'] }}" step="1" value="{{ $piece['quantity'] }}" required aria-label="{{ __('sites.cart.quantity') }}">
                                            <button type="submit">{{ __('sites.cart.update') }}</button>
                                        </form>
                                    @else
                                        {{-- P-626, point 5: the number stands, and beside it the reason it cannot change.
                                             A stepper that refuses is worse than no stepper; a bare «1» says nothing. The
                                             words appear only where the quantity is really fixed - a used piece is unique
                                             (P-614), and a new one whose shelf holds one is the same case. --}}
                                        <span class="cart__one">{{ $piece['quantity'] }}</span>
                                        <small class="cart__unique">{{ $piece['new'] ? __('sites.cart.only_one_left') : __('sites.cart.only_one') }}</small>
                                    @endif
                                </div>

                                <div class="mc-line-total"><span>{{ __('sites.cart.total') }}:</span><strong class="cart__sale-sum">{{ $money($piece['total']) }}</strong></div>
                            </article>
                        @endforeach

                        <div class="mc-subtotal">
                            <span>{{ __('sites.cart.sale_total') }}</span>
                            <strong class="cart__sale-total">{{ $money($saleTotal) }}</strong>
                            @if ($takes === 0)<small>{{ __('sites.cart.nothing_chosen') }}</small>@endif
                        </div>
                    </section>
                @endif

                <div class="mc-secondary">
                    {{-- P-604/P-615: the set as a link, PRINTED by the server - a visitor without JavaScript can read
                         it off the page and send it. The script adds «Скопіювати», and the system's own share sheet
                         where the browser has one. The link carries ids, dates and quantities - nothing a person
                         could be recognised by. --}}
                    <details class="cart__share" data-cart-share data-word-copy="{{ __('sites.cart.share_copy') }}" data-word-copied="{{ __('sites.cart.share_copied') }}" data-word-share="{{ __('sites.cart.share_now') }}" data-word-title="{{ __('sites.cart.share_title') }}">
                        <summary>{{ __('sites.cart.share') }}</summary>
                        <p class="hint">{{ __('sites.cart.share_hint') }}</p>
                        <input type="text" readonly value="{{ $shareUrl }}" aria-label="{{ __('sites.cart.share') }}" data-cart-share-link>
                    </details>
                    <a href="{{ $homeUrl }}">{{ __('sites.cart.continue') }}</a>
                </div>
            </div>

            {{-- P-342 / P-603: the way on. It is the SUBMIT of the ticks, not a link: the choice has to reach the
                 server before the first step, or the three steps would price a cart the visitor did not ask for. --}}
            <aside class="mc-checkout" aria-label="{{ __('sites.cart.checkout') }}">
                <div class="mc-summary">
                    <div>
                        <span>{{ __('sites.cart.chosen') }}: <b data-cart-takes>{{ $takes }}</b></span>
                        <small>{{ __('sites.cart.payable') }}</small>
                    </div>
                    <strong class="cart__payable">{{ $money($payable) }}</strong>
                </div>
                <button class="mc-primary" type="submit" form="cart-select" data-cart-checkout @disabled($takes === 0)>{{ __('sites.cart.checkout') }} ({{ $takes }})</button>
            </aside>
        </div>
    @else
        <p><a href="{{ $homeUrl }}">{{ __('sites.cart.continue') }}</a></p>
    @endif

    {{-- P-603: the ticks - «вибрати все», the count in the button, and the choice kept across a reload.
         P-612: cart-numbers.js stands FIRST and is `defer` like the rest, so document order is the order they
         run in: the scripts that change the cart on the spot both ask it where the server's numbers go. --}}
    @if ($lines !== [] || $sale !== [])
        <script src="/js/cart-numbers.js?v={{ filemtime(public_path('js/cart-numbers.js')) }}" defer></script>
        <script src="/js/cart-select.js?v={{ filemtime(public_path('js/cart-select.js')) }}" defer></script>
        <script src="/js/cart-share.js?v={{ filemtime(public_path('js/cart-share.js')) }}" defer></script>
        <script src="/js/cart-remove.js?v={{ filemtime(public_path('js/cart-remove.js')) }}" defer></script>
        <script src="/js/cart-quantity.js?v={{ filemtime(public_path('js/cart-quantity.js')) }}" defer></script>
    @endif
</div>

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
