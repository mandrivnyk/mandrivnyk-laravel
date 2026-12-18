{{--
    P-254: the facts of the title of the "Застава" block. P-270: it says what is on hand NOW and, when nothing is,
    how it ended; the list of what was once left is the table in the body (deposit.blade.php), unchanged.
    `$deposit` is OrderDepositPresenter::card(); `$deposit['heading']` is its four states. The shell is block-heading.
--}}
@component('filament.orders.block-heading', ['block' => 'deposit', 'title' => __('Застава')])
    <span class="adm-ord-heading__fact" data-heading-fact="taken" data-order-deposits-taken data-deposit-state="{{ $deposit['heading']['state'] }}">
        @if ($deposit['heading']['label'])
            <span class="fi-orders-muted">{{ $deposit['heading']['label'] }}</span>
        @endif
        @if ($deposit['heading']['state'] === 'none')
            <span data-deposit-none-taken>{{ $deposit['heading']['text'] }}</span>
        @else
            <span data-deposit-left-what>{{ $deposit['heading']['text'] }}</span>
        @endif
    </span>
@endcomponent
