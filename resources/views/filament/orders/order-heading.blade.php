{{--
    P-240: the title of the "Замовлення" block. Number first, the status right after it.
    Colour and icon come from OrderStatusLabels (the owner's data), never from here.
    Plain text and spans only: the whole header is the drag handle (P-159).
    Styling: adm-ord-heading in resources/css/filament/orders/order-card.css (ADR 0019).
--}}
@php
    use App\Modules\Orders\Filament\OrderCardPresenter as P;
    $color = P::statusColor($status);
    $icon = P::statusIcon($status);
@endphp
<span class="adm-ord-heading">
    <span class="adm-ord-heading__number" data-order-heading-number>{{ $number === null ? 'Замовлення' : 'Замовлення '.$number }}</span>
    <span class="adm-ord-heading__status fi-orders-status{{ $color ? ' fi-orders-status--'.$color : '' }}" data-order-heading-status>
        @if ($icon)<x-filament::icon :icon="$icon" class="adm-ord-heading__icon" data-order-heading-icon />@endif
        {{ P::statusLabel($status) }}
    </span>
</span>
