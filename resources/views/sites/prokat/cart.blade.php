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

    @if ($notRentable)
        <p class="cart__invalid" role="alert">{{ __('sites.cart.not_rentable') }}</p>
    @endif

    @if ($datesCorrected)
        <p class="cart__corrected" role="status">{{ __('sites.calculator.'.\App\Modules\Sites\Support\RentalDates::noticeKey($datesCorrected)) }}</p>
    @endif

    @if ($datesRefused)
        <p class="cart__invalid" role="alert">{{ __('sites.calculator.'.$datesRefused) }}</p>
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

    @if ($lines !== [])
        <table class="cart__lines">
            <thead>
                <tr>
                    <th scope="col">{{ __('sites.cart.item') }}</th>
                    <th scope="col">{{ __('sites.cart.period') }}</th>
                    <th scope="col">{{ __('sites.cart.days') }}</th>
                    <th scope="col">{{ __('sites.cart.quantity') }}</th>
                    <th scope="col">{{ __('sites.cart.unit') }}</th>
                    <th scope="col">{{ __('sites.cart.total') }}</th>
                    <th scope="col">{{ __('sites.deposit.label') }}</th>
                    <th scope="col"></th>
                </tr>
            </thead>
            <tbody>
                @foreach ($lines as $line)
                    <tr class="cart__line" data-line="{{ $line['id'] }}">
                        <td>
                            <a href="{{ $line['url'] }}">
                                @if ($line['image'])
                                    <x-catalogue.picture :image="$line['image']" :alt="$line['name']" />
                                @endif
                                <span>{{ $line['name'] }}</span>
                            </a>
                        </td>
                        <td>{{ $line['period'] }}</td>
                        <td>{{ $line['days'] }}@if ($line['weekend']) <span class="hint">{{ __('sites.cart.weekend') }}</span>@endif</td>
                        <td>
                            <form method="post" action="{{ $cartUrl }}update/" class="cart__quantity">
                                @csrf
                                <input type="hidden" name="line" value="{{ $line['id'] }}">
                                <input type="number" name="quantity" min="1" step="1" value="{{ $line['quantity'] }}" required aria-label="{{ __('sites.cart.quantity') }}">
                                <button type="submit">{{ __('sites.cart.update') }}</button>
                            </form>
                        </td>
                        <td>{{ $money($line['unit']) }}</td>
                        <td class="cart__rent">{{ $money($line['total']) }}</td>
                        <td class="cart__deposit"><x-storefront.deposit :sum="$line['deposit']" only="sum" /></td>
                        <td>
                            <form method="post" action="{{ $cartUrl }}remove/">
                                @csrf
                                <input type="hidden" name="line" value="{{ $line['id'] }}">
                                <button type="submit">{{ __('sites.cart.remove') }}</button>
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
            <dt>{{ __('sites.cart.deposit_total') }}</dt>
            <dd class="cart__deposit-total"><strong><x-storefront.deposit :sum="$totals['deposit']" only="sum" /></strong></dd>
        </dl>
        <p class="hint">{{ __('sites.cart.deposit_note') }}</p>
    @endif

    {{-- P-447: used pieces to buy. Apart from the rental table because they have none of its columns: no period, no days, no quantity (a piece is one), no deposit. --}}
    @if ($sale !== [])
        <h2>{{ __($saleKind === 'used' ? 'sites.cart.sale_heading' : 'sites.cart.sale_heading_'.$saleKind) }}</h2>
        <table class="cart__sale">
            <thead>
                <tr>
                    <th scope="col">{{ __('sites.cart.item') }}</th>
                    <th scope="col">{{ __('sites.cart.sale_price') }}</th>
                    <th scope="col"></th>
                </tr>
            </thead>
            <tbody>
                @foreach ($sale as $piece)
                    <tr class="cart__sale-line" data-piece="{{ $piece['id'] }}">
                        <td>
                            <a href="{{ $piece['url'] }}">
                                @if ($piece['image'])
                                    <x-catalogue.picture :image="$piece['image']" :alt="$piece['name']" />
                                @endif
                                <span>{{ $piece['name'] }}</span>
                            </a>
                        </td>
                        <td class="cart__sale-price">{{ $money($piece['price']) }}</td>
                        <td>
                            <form method="post" action="{{ $cartUrl }}unbuy/">
                                @csrf
                                <input type="hidden" name="piece" value="{{ $piece['id'] }}">
                                <button type="submit">{{ __('sites.cart.remove') }}</button>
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
        <p class="hint">{{ __($saleKind === 'used' ? 'sites.cart.sale_note' : 'sites.cart.sale_note_'.$saleKind) }}</p>
    @endif

    @if ($lines !== [] || $sale !== [])
        {{-- P-342: the way on. The same link for every cart; the checkout makes a request, not a booking. --}}
        <p class="cart__checkout"><a href="{{ $checkoutUrl }}">{{ __('sites.cart.checkout') }}</a></p>
    @endif

    <p><a href="{{ $homeUrl }}">{{ __('sites.cart.continue') }}</a></p>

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
