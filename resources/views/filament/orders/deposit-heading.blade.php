{{--
    P-254: the facts of the title of the "Застава" block: "Що лишив клієнт" WITH what it names (P-168, ADR 0015),
    or that the deposit is not taken yet. It moved here from the body; the table of the rows (state, who, how
    it ended, the buttons) stays in the body. `$deposit` is OrderDepositPresenter::card(). The shell is block-heading.
--}}
@component('filament.orders.block-heading', ['block' => 'deposit', 'title' => 'Застава'])
    <span class="adm-ord-heading__fact" data-heading-fact="taken" data-order-deposits-taken>
        <span class="fi-orders-muted">Що лишив клієнт:</span>
        @if ($deposit['taken'] === [])
            <span data-deposit-none-taken>Заставу ще не взято.</span>
        @else
            <span data-deposit-left-what>{{ implode(', ', array_column($deposit['taken'], 'what')) }}</span>
        @endif
    </span>
@endcomponent
