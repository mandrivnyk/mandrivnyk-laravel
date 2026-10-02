{{--
    docs/tasks/P-70-order-delivery.md: block "Доставка", read-only. Reads the
    order's own columns through the presenter, never the client. An order with
    no recorded delivery says so in words: an empty block reads as pickup.
--}}
@php
    use App\Modules\Orders\Filament\OrderCardPresenter as P;
    $delivery = P::delivery($order);
@endphp

@if ($delivery['unknown'])
    <p class="fi-orders-delivery-unknown">
        <span class="fi-orders-muted" @if ($delivery['hint']) title="{{ $delivery['hint'] }}" @endif>{{ $delivery['reason'] }}</span>
    </p>
    @if ($delivery['hint'])
        <p class="fi-orders-muted fi-orders-note-delivery">{{ $delivery['hint'] }}</p>
    @endif
@else
    <dl class="fi-orders-facts fi-orders-delivery">
        @foreach ($delivery['rows'] as $label => $value)
            <div><dt>{{ $label }}</dt><dd>{{ $value }}</dd></div>
        @endforeach
    </dl>
@endif
