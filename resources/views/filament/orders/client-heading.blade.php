{{--
    P-254: the facts of the title of the "Клієнт" block (name and phone, nothing else; the delivery address
    belongs to the order). The client's number is NOT here: the owner does not need it (P-254, reopened 2026-10-12;
    people look a client up by phone and name). The facts moved here from the body, which is empty on purpose:
    something else about the client will be written there. The shell is block-heading. No client in the base: the
    sentence stands in the title as the one fact, in words (it was the body's before).
--}}
@php
    use App\Modules\Orders\Filament\OrderCardPresenter as P;
@endphp
@component('filament.orders.block-heading', ['block' => 'client', 'title' => __('Клієнт')])
    @if ($order->customer === null)
        <span class="adm-ord-heading__fact fi-orders-muted" data-heading-fact="no-client">{{ __('Клієнта із цим номером у базі немає.') }}</span>
    @else
        @if (P::isNewClient($order))
            <span class="adm-ord-heading__fact fi-orders-badge-new" data-heading-fact="new-client">{{ __(P::NEW_CLIENT) }}</span>
        @endif
        {{-- P-266: the name is the way to the client's card, for those who may open it (ClientPolicy::view); the others keep the plain name. --}}
        <span class="adm-ord-heading__fact" data-heading-fact="name">
            @can('view', $order->customer)
                <a data-client-link class="adm-ord-product-link" href="{{ \App\Modules\Customers\Filament\Resources\Clients\ClientResource::getUrl('view', ['record' => $order->customer]) }}">{{ $order->customer->name ?: '—' }}</a>
            @else
                {{ $order->customer->name ?: '—' }}
            @endcan
        </span>
        <span class="adm-ord-heading__fact" data-heading-fact="phone">{{ $order->customer->phone ?: '—' }}</span>
    @endif
@endcomponent
