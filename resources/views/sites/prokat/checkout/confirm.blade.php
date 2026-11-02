{{-- P-342: step 3 of the checkout, the confirmation. Variables: $lines and $totals (CartPage), $sale and $saleTotal (P-447: used pieces to buy), $contact, $delivery,
     $deliveryMethod, $comment, $problems, $confirmUrl, $deliveryUrl. It shows what the visitor chose, the same page for
     every product (ADR 0010), and says the manager sends the payment details: no online payment, no choice of one. --}}
@extends('sites.prokat.layouts.app', ['title' => __('sites.checkout.title'), 'noindex' => true])

@php($currency = __('sites.calculator.currency'))
@php($money = fn ($value) => number_format($value, 0, '', ' ').' '.$currency)

@section('content')
    <h1>{{ __('sites.checkout.h1') }}</h1>
    @include('sites.prokat.checkout.steps')

    @if ($lines !== [])
    {{-- P-493: the same table as the cart's, for the same reason - the period and the deposit were columns, and
         eight columns did not fit the width (the card measures it). Here there is no row to remove and no
         quantity to change, so it is four columns and the facts of the thing stand in its own cell. --}}
    <table class="checkout__lines">
        <thead>
            <tr>
                <th scope="col">{{ __('sites.cart.item') }}</th>
                <th scope="col">{{ __('sites.cart.unit') }}</th>
                <th scope="col">{{ __('sites.cart.quantity') }}</th>
                <th scope="col">{{ __('sites.cart.total') }}</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($lines as $line)
                <tr class="checkout__line">
                    <td class="checkout__item">
                        <span class="checkout__name">{{ $line['name'] }}</span>
                        @if ($line['variantLabel'] !== null)
                            <p class="cart__variant">{{ $line['variantLabel'] }}</p>
                        @endif
                        <dl class="cart__facts">
                            <dt>{{ __('sites.cart.line_days') }}</dt>
                            <dd>{{ $line['days'] }}</dd>
                            <dt>{{ __('sites.cart.pickup') }}</dt>
                            <dd>{{ $line['pickup'] }}</dd>
                            <dt>{{ __('sites.cart.hand_back') }}</dt>
                            <dd>{{ $line['return'] }}</dd>
                        </dl>
                    </td>
                    {{-- P-605: the labels a phone needs - there the head row is gone and every value says what
                         it is, exactly as the cart's own lines do since P-601. --}}
                    <td data-label="{{ __('sites.cart.unit') }}">{{ $money($line['unit']) }}</td>
                    <td data-label="{{ __('sites.cart.quantity') }}">{{ $line['quantity'] }}</td>
                    <td data-label="{{ __('sites.cart.total') }}">{{ $money($line['total']) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
    <dl class="checkout__totals">
        <dt>{{ __('sites.cart.rent_total') }}</dt>
        <dd><strong>{{ $money($totals['rent']) }}</strong></dd>
    </dl>
    <div class="cart__strip">
        <x-storefront.deposit :sum="$totals['deposit']" :label="__('sites.cart.deposit_total')" lines class="cart__strip-deposit" />
        <p class="cart__strip-note">{{ __('sites.cart.deposit_note') }}</p>
    </div>
    @endif

    {{-- P-447: the used pieces to buy; the price is the whole of it. --}}
    @if ($sale !== [])
        <h2>{{ __($saleKind === 'used' ? 'sites.cart.sale_heading' : 'sites.cart.sale_heading_'.$saleKind) }}</h2>
        <table class="checkout__sale">
            <tbody>
                @foreach ($sale as $piece)
                    <tr class="checkout__sale-line">
                        <td>{{ $piece['name'] }}</td>
                        <td>{{ $money($piece['price']) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
        <dl class="checkout__totals">
            <dt>{{ __('sites.cart.sale_total') }}</dt>
            <dd><strong>{{ $money($saleTotal) }}</strong></dd>
        </dl>
    @endif

    <h2>{{ __('sites.checkout.steps.contacts') }}</h2>
    <p class="checkout__summary">{{ $contact['name'] }}, {{ $contact['phone'] }}@if ($contact['email'] !== ''), {{ $contact['email'] }}@endif</p>

    <h2>{{ __('sites.checkout.steps.delivery') }}</h2>
    <p class="checkout__summary">
        {{ __('sites.checkout.method.'.$deliveryMethod->value) }}
        @foreach (['city', 'branch_name', 'branch_address', 'address'] as $field)
            @if ($delivery[$field] !== ''), {{ $delivery[$field] }}@endif
        @endforeach
    </p>

    <h2>{{ __('sites.checkout.payment') }}</h2>
    <p class="checkout__note">{{ __('sites.checkout.payment_text') }}</p>

    <form method="post" action="{{ $confirmUrl }}" class="checkout__form" novalidate>
        @csrf
        <p class="checkout__field">
            <label for="checkout-comment">{{ __('sites.checkout.comment') }}</label>
            <textarea id="checkout-comment" name="comment" rows="3" maxlength="2000">{{ $comment }}</textarea>
            @isset($problems['comment'])<span class="checkout__error" role="alert">{{ __('sites.checkout.errors.long') }}</span>@endisset
        </p>
        <p class="checkout__note">{{ __('sites.checkout.request_text') }}</p>
        <p class="checkout__actions">
            <a href="{{ $deliveryUrl }}">{{ __('sites.checkout.back') }}</a>
            <button type="submit">{{ __('sites.checkout.send') }}</button>
        </p>
    </form>
@endsection
