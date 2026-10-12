{{--
    P-254: the facts of the title of the "Клієнт" block (docs/tasks/P-60-orders-admin.md: name, phone and the
    client's id, nothing else; the delivery address belongs to the order). They moved here from the body, which
    is empty on purpose: something else about the client will be written there. The shell is block-heading.
    There is no client screen yet, so the id is a plain reference, not a link. No client in the base: the
    sentence stands in the title as the one fact, in words (it was the body's before).
--}}
@php
    use App\Modules\Orders\Filament\OrderCardPresenter as P;
@endphp
@component('filament.orders.block-heading', ['block' => 'client', 'title' => 'Клієнт'])
    @if ($order->customer === null)
        <span class="adm-ord-heading__fact fi-orders-muted" data-heading-fact="no-client">Клієнта із цим номером у базі немає.</span>
    @else
        @if (P::isNewClient($order))
            <span class="adm-ord-heading__fact fi-orders-badge-new" data-heading-fact="new-client">{{ P::NEW_CLIENT }}</span>
        @endif
        <span class="adm-ord-heading__fact" data-heading-fact="name">{{ $order->customer->name ?: '—' }}</span>
        <span class="adm-ord-heading__fact" data-heading-fact="phone">{{ $order->customer->phone ?: '—' }}</span>
        <span class="adm-ord-heading__fact" data-heading-fact="number">Клієнт № {{ $order->customer->id }}</span>
    @endif
@endcomponent
