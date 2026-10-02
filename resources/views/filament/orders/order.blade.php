{{--
    docs/tasks/P-60-orders-admin.md: block "Замовлення", read-only. `$order`
    arrives loaded; nothing here queries. Styling: fi-orders-* in
    resources/css/filament/rental/catalogue-variants.css (ADR 0019).
--}}
@php
    use App\Modules\Orders\Filament\OrderCardPresenter as P;
@endphp

<dl class="fi-orders-facts">
    <div><dt>Номер</dt><dd>{{ $order->legacy_id ?? '—' }}</dd></div>
    <div><dt>Дата</dt><dd>{{ $order->created_at?->format('d.m.Y H:i') ?? '—' }}</dd></div>
    <div><dt>Статус</dt><dd>{{ P::statusLabel($order->status) }}</dd></div>
    <div><dt>Канал</dt><dd>{{ P::channelLabel($order->channel) }}</dd></div>
    <div><dt>Разом</dt><dd>{{ P::money($order->total_amount) }}</dd></div>
    <div><dt>Знижка</dt><dd>{{ P::money($order->discount_amount) }}</dd></div>
    <div><dt>Вартість доставки</dt><dd>{{ P::money($order->shipping_amount) }}</dd></div>
    <div><dt>Коментар</dt><dd>{{ $order->comment ?: '—' }}</dd></div>
</dl>
