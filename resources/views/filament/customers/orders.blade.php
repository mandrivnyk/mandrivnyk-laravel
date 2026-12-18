{{--
    docs/tasks/P-61-clients-admin.md: block "Замовлення". All of the client's
    orders from every site, newest first, each linking to the P-60 card.
    `$client->orders` arrives loaded.
--}}
@php
    use App\Modules\Customers\Filament\ClientCardPresenter as P;
    use App\Modules\Orders\Filament\OrderCardPresenter as O;
    use App\Modules\Orders\Filament\Resources\Orders\OrderResource;
@endphp

@if ($client->orders->isEmpty())
    <p class="fi-clients-muted">{{ __('Замовлень немає.') }}</p>
@else
    <table class="fi-clients-table adm-rows">
        <thead>
            <tr><th>№</th><th>{{ __('Сайт') }}</th><th>{{ __('Дата') }}</th><th>{{ __('Статус') }}</th><th class="fi-clients-num">{{ __('Сума') }}</th></tr>
        </thead>
        <tbody>
            @foreach ($client->orders as $order)
                <tr>
                    <td class="fi-clients-order"><a href="{{ OrderResource::getUrl('view', ['record' => $order]) }}">{{ $order->legacy_id ?? $order->id }}</a></td>
                    <td>{{ P::siteLabel($order->site) }}</td>
                    <td>{{ \App\Modules\Rental\ShopTime::format($order->created_at) }}</td>
                    <td>{{ O::statusLabel($order->status) }}</td>
                    <td class="fi-clients-num">{{ O::money($order->total_amount) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
@endif
