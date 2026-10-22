{{-- P-423 / P-424: the cabinet. Who is in, the buyer's orders newest first with their dates, the way out. Reads only. Variables: $values (name, email), $orders (AccountOrders::listFor), $urls. --}}
@extends('sites.prokat.layouts.app', ['title' => __('account.home.title'), 'noindex' => true])

@section('content')
    <h1>{{ __('account.home.h1', ['name' => $values['name']]) }}</h1>
    <p>{{ __('account.home.text', ['email' => $values['email']]) }}</p>

    <h2>{{ __('account.orders.h2') }}</h2>
    @if ($orders === [])
        <p class="cabinet__empty">{{ __('account.orders.empty') }}</p>
        <p><a href="{{ $urls['home'] }}">{{ __('account.orders.to_catalogue') }}</a></p>
    @else
        <ul class="cabinet__orders">
            @foreach ($orders as $order)
                <li class="cabinet__order">
                    <a class="cabinet__order-link" href="{{ $urls['account'] }}orders/{{ $order['id'] }}/">{{ $order['number'] ?? __('account.orders.no_number') }}</a>
                    <span class="cabinet__order-status">{{ $order['status'] }}</span>
                    @if ($order['from'] !== null)
                        <span class="cabinet__order-dates">{{ __('account.orders.dates', ['from' => $order['from'], 'to' => $order['to']]) }}</span>
                    @endif
                    <span class="cabinet__order-total">{{ $order['total'] }}</span>
                </li>
            @endforeach
        </ul>
    @endif

    <form method="post" action="{{ $urls['logout'] }}" class="checkout__form">
        @csrf
        <p class="checkout__actions"><button type="submit">{{ __('account.home.logout') }}</button></p>
    </form>
@endsection
