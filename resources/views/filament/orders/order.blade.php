{{--
    docs/tasks/P-60-orders-admin.md: block "Замовлення", read-only. `$order`
    arrives loaded; nothing here queries. Styling: fi-orders-* in
    resources/css/filament/rental/catalogue-variants.css (ADR 0019).
--}}
@php
    use App\Modules\Orders\Filament\OrderCardPresenter as P;
@endphp

{{--
    P-132 / P-155: edit is not a status. It stands above the facts, away from the
    transition buttons below, and is a different link from them. Ours: a link to the
    edit page. Imported (P-85, ADR 0029): the reason, the horizon and where to fix
    it now, in words, visible without a hover (the pattern of P-79).
--}}
@if (($editRefusal = P::editRefusal($order)) !== null)
    <p class="fi-orders-transition-refusal fi-orders-edit-refusal">{{ $editRefusal }}</p>
@else
    @can('update', $order)
        <p class="adm-ord-edit">
            <a class="adm-ord-edit__button" data-order-edit href="{{ \App\Modules\Orders\Filament\Resources\Orders\OrderResource::getUrl('edit', ['record' => $order]) }}">Редагувати замовлення</a>
        </p>
    @endcan
@endif

<dl class="fi-orders-facts">
    <div><dt>Номер</dt><dd>{{ \App\Modules\Orders\Numbering\OrderNumber::format($order->number) ?? P::NUMBER_NONE_REASON }}</dd></div>
    <div><dt>Дата</dt><dd>{{ $order->created_at?->format('d.m.Y H:i') ?? '—' }}</dd></div>
    <div><dt>Статус</dt><dd><span class="fi-orders-status{{ ($statusColor = P::statusColor($order->status)) ? ' fi-orders-status--'.$statusColor : '' }}">{{ P::statusLabel($order->status) }}</span></dd></div>
    @if (($issuedLine = \App\Modules\Orders\Filament\OrderDepositPresenter::issuedLine($order)) !== null)
        <div><dt>Видача речей</dt><dd data-order-issued-items>{{ $issuedLine }}</dd></div>
    @endif
    <div><dt>Канал</dt><dd>{{ P::channelLabel($order->channel) }}</dd></div>
    {{-- P-199: the total is what the client pays, the discount already taken off; the card says so. --}}
    <div><dt>Разом до сплати</dt><dd>{{ P::money($order->total_amount) }}{{ P::discountIsOff($order) ? ' (знижку вже віднято)' : '' }}</dd></div>
    <div><dt>Знижка</dt><dd>{{ P::money($order->discount_amount) }}{{ P::discountIsOff($order) ? ' (входить у «Разом до сплати», окремо не додається)' : '' }}</dd></div>
    {{-- P-199: the recipient pays the carrier; "0 грн" here would read as free delivery. --}}
    <div><dt>Оплата доставки</dt><dd>Одержувач платить перевізникові; у суму не входить</dd></div>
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
