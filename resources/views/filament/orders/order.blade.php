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
            <a class="adm-ord-edit__button" data-order-edit href="{{ \App\Modules\Orders\Filament\Resources\Orders\OrderResource::getUrl('edit', ['record' => $order]) }}">{{ __('Редагувати замовлення') }}</a>
        </p>
    @endcan
@endif

{{-- P-217 / P-240: the number moved into the title; the warning about a provisional one stays in words. --}}
@if (\App\Modules\Orders\Numbering\OrderNumber::isProvisional($order->number))
    <p class="fi-orders-transition-refusal" data-order-provisional-note>{{ __(P::NUMBER_PROVISIONAL_NOTE) }}</p>
@endif

<dl class="fi-orders-facts">
    <div><dt>{{ __('Дата') }}</dt><dd>{{ \App\Modules\Rental\ShopTime::format($order->created_at) ?? '—' }}</dd></div>
    @if (($issuedLine = \App\Modules\Orders\Filament\OrderDepositPresenter::issuedLine($order)) !== null)
        <div><dt>{{ __('Видача речей') }}</dt><dd data-order-issued-items>{{ $issuedLine }}</dd></div>
    @endif
    <div><dt>{{ __('Канал') }}</dt><dd>{{ P::channelLabel($order->channel) }}</dd></div>
    {{-- P-199: the total is what the client pays, the discount already taken off; the card says so. --}}
    <div><dt>{{ __('Разом до сплати') }}</dt><dd>{{ P::money($order->total_amount) }}{{ P::discountIsOff($order) ? ' ('.__('знижку вже віднято').')' : '' }}</dd></div>
    <div><dt>{{ __('Знижка') }}</dt><dd>{{ P::money($order->discount_amount) }}{{ P::discountIsOff($order) ? ' ('.__('входить у «Разом до сплати», окремо не додається').')' : '' }}</dd></div>
    {{-- P-199: the recipient pays the carrier; "0 грн" here would read as free delivery. --}}
    <div><dt>{{ __('Оплата доставки') }}</dt><dd>{{ __('Одержувач платить перевізникові; у суму не входить') }}</dd></div>
    <div><dt>{{ __('Коментар') }}</dt><dd>{{ $order->comment ?: '—' }}</dd></div>
</dl>

{{--
    P-84 / P-240: the buttons of the ladder stand in the title of the block (order-heading.blade.php), not
    here. What stays is the reason an imported order (P-85, ADR 0029) has none, in the exception's own words;
    the operation refuses it anyway.
--}}
@if (($refusal = P::transitionRefusal($order)) !== null)
    <p class="fi-orders-transition-refusal">{{ $refusal }}</p>
@endif
