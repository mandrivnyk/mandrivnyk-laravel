{{--
    P-240: the facts of the title of the "Замовлення" block (the shell is block-heading.blade.php, P-254): the
    status right after the number, then the buttons of the other steps of the ladder (`$steps`; null: none to
    show, an imported order or no right to transition).
    Colour and icon come from OrderStatusLabels (the owner's data), never from here.
    The status is where we stand: with a ladder it is marked as the current step and is NOT a button.
    P-252: the block is dragged by its grip (the icon of the Section), not by this title, so the buttons here
    are safe to press.
--}}
@php
    use App\Modules\Orders\Filament\OrderCardPresenter as P;
    $color = P::statusColor($status);
    $icon = P::statusIcon($status);
@endphp
@component('filament.orders.block-heading', ['block' => 'order', 'title' => $number === null ? __('Замовлення') : __('Замовлення').' '.$number])
    <span class="adm-ord-heading__status fi-orders-status{{ $color ? ' fi-orders-status--'.$color : '' }}" data-order-heading-status @if ($steps !== null) aria-current="step" data-order-current-step @endif>
        @if ($icon)<x-filament::icon :icon="$icon" class="adm-ord-heading__icon" data-order-heading-icon />@endif
        {{ P::statusLabel($status) }}
    </span>
    @if ($steps !== null)
        <span class="fi-orders-transition__buttons" data-order-transition-buttons>
            @foreach ($steps as $step)
                <button
                    type="button"
                    class="fi-orders-transition__button"
                    wire:click="mountAction('transition', { status: '{{ $step->value }}' })"
                >{{ P::statusLabel($step) }}</button>
            @endforeach
        </span>
    @endif
@endcomponent
