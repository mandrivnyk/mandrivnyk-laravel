{{--
    docs/tasks/P-149-deposit-rules.md: block "Застава", read-only. `$deposit` is
    OrderDepositPresenter::card(): the order's own copied terms and stored sums,
    never today's settings. Nothing here queries.
--}}
@php
    use App\Modules\Orders\Filament\OrderDepositPresenter as D;
@endphp

@if (! $deposit['has_lines'])
    <p class="fi-orders-muted">{{ D::NO_RENTAL_LINES }}</p>
@else
    @if ($deposit['custom'])
        <div class="fi-orders-create-warning" data-order-deposit="custom">
            <strong>Індивідуальна застава — відступ від правила</strong>
            <dl class="fi-orders-facts">
                <div><dt>Сума</dt><dd data-deposit-custom-amount>{{ $deposit['custom']['amount'] }}</dd></div>
                <div><dt>Що погоджено</dt><dd data-deposit-custom-note>{{ $deposit['custom']['note'] }}</dd></div>
            </dl>
        </div>
    @endif

    @if ($deposit['recorded'] || $deposit['full'] !== null)
        <p class="fi-orders-muted">{{ $deposit['custom'] ? 'За правилом було б:' : 'За правилом:' }}</p>
        <dl class="fi-orders-facts" data-order-deposit="rule">
            <div><dt>Повна сума</dt><dd data-deposit-full>{{ $deposit['full'] ?? 'невідомо' }}</dd></div>
            @if ($deposit['recorded'])
                <div><dt>З документом</dt><dd data-deposit-with-document>{{ $deposit['with_document'] ?? 'невідомо' }}</dd></div>
                <div><dt>Документи</dt><dd data-deposit-documents>{{ implode(', ', $deposit['documents']) }}</dd></div>
                <div><dt>Форми внеску</dt><dd data-deposit-forms>{{ implode(', ', $deposit['forms']) }}</dd></div>
            @endif
        </dl>
    @endif

    @if (! $deposit['recorded'])
        <p class="fi-orders-muted" data-deposit-terms-missing>{{ D::TERMS_NOT_RECORDED }}</p>
    @endif
    @if ($deposit['unknown_lines'] > 0)
        <p class="fi-orders-muted" data-deposit-unknown>
            @if ($deposit['partial']){{ D::SOME_UNKNOWN }} @endif
            Позицій без суми застави: {{ $deposit['unknown_lines'] }}.
        </p>
    @endif
@endif
