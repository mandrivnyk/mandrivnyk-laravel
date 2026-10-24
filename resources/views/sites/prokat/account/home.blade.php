{{-- P-423 / P-424: the cabinet. Who is in, the buyer's orders newest first with their dates, the way out. Reads only. P-426: what a claim of an old number handed over, and the notice that the history is incomplete when it is. P-432: the numbers shut for the account, with whom to ask ($closures). Variables: $values (name, email), $orders (AccountOrders::listFor), $claims (AccountClaim of the account), $claimStatus (flash), $urls. --}}
@extends('sites.prokat.layouts.app', ['title' => __('account.home.title'), 'noindex' => true])

@section('content')
    <h1>{{ __('account.home.h1', ['name' => $values['name']]) }}</h1>
    <p>{{ __('account.home.text', ['email' => $values['email']]) }}</p>

    @if (!empty($claimStatus))
        <p class="checkout__note" role="status" data-claim-status="{{ $claimStatus }}">{{ __('account.claim.status.'.$claimStatus) }}</p>
    @endif
    @foreach ($closures as $closure)
        <p class="checkout__note" role="status" data-claim-closed="{{ $closure['state'] }}">{{ __('account.claim.closed.'.$closure['state'], ['tail' => substr($closure['phone_key'], -3)]) }}</p>
    @endforeach
    @foreach ($claims as $claim)
        @if ($claim->managerState() !== null)
            <p class="checkout__note" role="status" data-claim-manager-state="{{ $claim->managerState() }}" data-claim="{{ $claim->id }}">{{ __('account.claim.manager.'.$claim->managerState(), ['tail' => substr($claim->phone_key, -3)]) }}</p>
        @endif
        @if ($claim->isIncomplete())
            <p class="checkout__note" role="status" data-history-incomplete data-claim="{{ $claim->id }}">{{ __('account.claim.incomplete', ['tail' => substr($claim->phone_key, -3)]) }}</p>
        @endif
    @endforeach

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

    <p data-claim-invite>{{ __('account.claim.invite') }} <a href="{{ $urls['claim'] }}">{{ __('account.claim.invite_link') }}</a></p>

    <form method="post" action="{{ $urls['logout'] }}" class="checkout__form">
        @csrf
        <p class="checkout__actions"><button type="submit">{{ __('account.home.logout') }}</button></p>
    </form>
@endsection
