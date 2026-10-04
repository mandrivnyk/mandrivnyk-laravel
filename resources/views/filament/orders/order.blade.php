{{--
    docs/tasks/P-60-orders-admin.md: block "Замовлення", read-only. `$order`
    arrives loaded; nothing here queries. Styling: fi-orders-* in
    resources/css/filament/rental/catalogue-variants.css (ADR 0019).
--}}
@php
    use App\Modules\Orders\Filament\OrderCardPresenter as P;
@endphp

<dl class="fi-orders-facts">
    <div><dt>Номер</dt><dd>{{ \App\Modules\Orders\Numbering\OrderNumber::format($order->number) ?? P::NUMBER_NONE_REASON }}</dd></div>
    <div><dt>Дата</dt><dd>{{ $order->created_at?->format('d.m.Y H:i') ?? '—' }}</dd></div>
    <div><dt>Статус</dt><dd><span class="fi-orders-status{{ ($statusColor = P::statusColor($order->status)) ? ' fi-orders-status--'.$statusColor : '' }}">{{ P::statusLabel($order->status) }}</span></dd></div>
    <div><dt>Канал</dt><dd>{{ P::channelLabel($order->channel) }}</dd></div>
    <div><dt>Разом</dt><dd>{{ P::money($order->total_amount) }}</dd></div>
    <div><dt>Знижка</dt><dd>{{ P::money($order->discount_amount) }}</dd></div>
    <div><dt>Вартість доставки</dt><dd>{{ P::money($order->shipping_amount) }}</dd></div>
    <div><dt>Коментар</dt><dd>{{ $order->comment ?: '—' }}</dd></div>
</dl>

{{--
    P-84: a transition to any other status, with an optional note. The labels
    are the journal's (P::statusLabel). An imported order (P-85, ADR 0029) gets
    the reason instead of buttons, in the exception's own words; the operation
    refuses it anyway.
--}}
@if (($refusal = P::transitionRefusal($order)) !== null)
    <p class="fi-orders-transition-refusal">{{ $refusal }}</p>
@else
    @can('transition', $order)
        <div class="fi-orders-transition">
            <p class="fi-orders-transition__title">Перевести в стан</p>
            <div class="fi-orders-transition__buttons">
                @foreach (P::transitionTargets($order) as $target)
                    <button
                        type="button"
                        class="fi-orders-transition__button"
                        wire:click="mountAction('transition', { status: '{{ $target->value }}' })"
                    >{{ P::statusLabel($target) }}</button>
                @endforeach
            </div>
        </div>
    @endcan
@endif
