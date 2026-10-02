{{--
    docs/tasks/P-60-orders-admin.md: block "Клієнт": name, phone and the
    client's id, nothing else (the delivery address belongs to the order).
    There is no client screen yet, so the id is a plain reference, not a link.
--}}
@if ($order->customer === null)
    <p class="fi-orders-muted">Клієнта із цим номером у базі немає.</p>
@else
    <dl class="fi-orders-facts">
        <div><dt>Імʼя</dt><dd>{{ $order->customer->name ?: '—' }}</dd></div>
        <div><dt>Телефон</dt><dd>{{ $order->customer->phone ?: '—' }}</dd></div>
        <div><dt>Клієнт №</dt><dd>{{ $order->customer->id }}</dd></div>
    </dl>
@endif
