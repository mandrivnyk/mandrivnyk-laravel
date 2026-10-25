{{-- P-424: one order of the buyer. Prints only what AccountOrders gives; every sum is the stored one. Variables: $order, $urls. --}}
@extends('sites.prokat.layouts.app', ['title' => filled($order['number']) ? __('account.order.title', ['number' => $order['number']]) : __('account.order.title_no_number'), 'noindex' => true])

@section('content')
    <p><a href="{{ $urls['home'] }}">{{ __('account.order.back') }}</a></p>
    {{-- P-434: an order with no number to show says so in one phrase; "Замовлення :number" with the phrase put into :number read "Замовлення Замовлення без номера". --}}
    <h1>{{ filled($order['number']) ? __('account.order.h1', ['number' => $order['number']]) : __('account.order.h1_no_number') }}</h1>
    <p class="cabinet__order-status">{{ __('account.order.status') }}: {{ $order['status'] }}</p>
    @if ($order['to'] !== null)
        <p class="cabinet__return">{{ __('account.order.return_by') }}: <strong>{{ $order['to'] }}</strong></p>
    @endif

    <h2>{{ __('account.order.items') }}</h2>
    <ul class="cabinet__lines">
        @foreach ($order['lines'] as $line)
            <li class="cabinet__line">
                <span class="cabinet__line-name">{{ $line['name'] }} × {{ $line['quantity'] }}</span>
                @if ($line['rental'])
                    <span class="cabinet__line-dates">{{ __('account.orders.dates', ['from' => $line['from'], 'to' => $line['to']]) }}</span>
                    @if ($line['cancelled'])<span class="cabinet__line-note">{{ __('account.order.cancelled') }}</span>@endif
                    @if ($line['deposit'] !== null)<span class="cabinet__line-deposit">{{ __('account.order.deposit') }}: {{ $line['deposit'] }}</span>@endif
                @endif
                <span class="cabinet__line-sum">{{ $line['sum'] }}</span>
            </li>
        @endforeach
    </ul>
    <p class="cabinet__total">{{ __('account.order.total') }}: <strong>{{ $order['total'] }}</strong></p>

    @if ($order['deposit']['has_rental'])
        <h2>{{ __('account.order.deposit') }}</h2>
        @if ($order['deposit']['total'] !== null)
            <p>{{ __('account.order.deposit_total') }}: <strong>{{ $order['deposit']['total'] }}</strong></p>
        @endif
        @if ($order['deposit']['recorded'])
            <p>{{ __('account.order.deposit_percent', ['percent' => $order['deposit']['percent']]) }}</p>
            @if ($order['deposit']['documents'] !== [])
                <p>{{ __('account.order.deposit_documents') }}: {{ implode(', ', \App\Modules\Sites\Catalogue\DepositNames::all($order['deposit']['documents'])) }}</p>
            @endif
            @if ($order['deposit']['forms'] !== [])
                <p>{{ __('account.order.deposit_forms') }}: {{ implode(', ', \App\Modules\Sites\Catalogue\DepositNames::all($order['deposit']['forms'])) }}</p>
            @endif
        @else
            <p class="cabinet__empty">{{ __('account.order.deposit_unrecorded') }}</p>
        @endif
        @if ($order['deposit']['custom'] !== null)
            <p>{{ __('account.order.deposit_custom') }}: <strong>{{ $order['deposit']['custom']['amount'] }}</strong> - {{ $order['deposit']['custom']['note'] }}</p>
        @endif
    @endif
@endsection
