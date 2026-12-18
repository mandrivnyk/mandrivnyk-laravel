{{--
    docs/tasks/P-149-deposit-rules.md: block "Застава", read-only. `$deposit` is
    OrderDepositPresenter::card(): the order's own copied terms and stored sums,
    never today's settings. Nothing here queries.
--}}
@php
    use App\Modules\Orders\Filament\OrderDepositPresenter as D;
@endphp

@if (! $deposit['has_lines'])
    <p class="fi-orders-muted">{{ __(D::NO_RENTAL_LINES) }}</p>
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
        <p class="fi-orders-muted" data-deposit-terms-missing>{{ __(D::TERMS_NOT_RECORDED) }}</p>
    @endif
    @if ($deposit['unknown_lines'] > 0)
        <p class="fi-orders-muted" data-deposit-unknown>
            @if ($deposit['partial']){{ __(D::SOME_UNKNOWN) }} @endif
            Позицій без суми застави: {{ $deposit['unknown_lines'] }}.
        </p>
    @endif
@endif

{{--
    P-168 (ADR 0015): what the client actually left, apart from what the rule expects above.
    P-254: the line "Що лишив клієнт" with its value stands in the title of the block (deposit-heading.blade.php);
    the rows (state, who, how it ended) and the buttons stay here, since a button belongs to its row.
    Buttons only for our own orders and a role that may write; the actions refuse the rest anyway.
--}}
<div class="adm-rows" data-order-deposit-rows>
    @if ($deposit['taken'] !== [])
        <table class="fi-orders-table">
            <thead>
                <tr><th>Що</th><th>Стан</th><th>Хто взяв і коли</th><th>Чим закрито</th><th></th></tr>
            </thead>
            <tbody>
                @foreach ($deposit['taken'] as $row)
                    <tr data-deposit-row="{{ $row['id'] }}">
                        <td>{{ $row['what'] }}@if ($row['expected']) <span class="fi-orders-muted">(очікувалось {{ $row['expected'] }})</span>@endif@if ($row['partner'])<br><span class="fi-orders-muted" data-deposit-partner>одна застава: гроші й документ, узяті разом ({{ $row['partner'] }})</span>@endif</td>
                        <td>{{ $row['status'] }}</td>
                        <td>{{ $row['by'] ?? '—' }}, {{ $row['at'] }}</td>
                        <td>
                            {{ $row['outcome'] ?? '—' }}
                            @if ($row['reason'])<br><span class="fi-orders-muted">{{ $row['reason'] }} ({{ $row['unit'] }})</span>@endif
                        </td>
                        <td>
                            @if ($row['held'] && $deposit['can_act'])
                                <div class="adm-ord-deposit__buttons">
                                    <button type="button" class="adm-ord-deposit__button" data-deposit-return wire:click="mountAction('returnDeposit', { deposit: {{ $row['id'] }} })">Повернути</button>
                                    @if (! $row['document'])
                                        <button type="button" class="adm-ord-deposit__button" data-deposit-withhold wire:click="mountAction('withholdDeposit', { deposit: {{ $row['id'] }} })">Утримати</button>
                                    @endif
                                </div>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
    @if ($deposit['can_act'])
        <div class="adm-ord-deposit__buttons">
            {{-- P-270: the whole deposit back at once; with one part on hand the row's own button is that. --}}
            @if ($deposit['held_count'] > 1)
                <button type="button" class="adm-ord-deposit__button" data-deposit-return-all wire:click="mountAction('returnAllDeposits')">Повернути всю заставу</button>
            @endif
            {{-- P-210: not offered where TakeDeposit would refuse; the reason stands beside it, not in a hover. --}}
            @if ($deposit['can_take'])
                <button type="button" class="adm-ord-deposit__button" data-deposit-take wire:click="mountAction('takeDeposit')">Узяти заставу</button>
            @else
                <button type="button" class="adm-ord-deposit__button" data-deposit-take disabled aria-disabled="true">Узяти заставу</button>
            @endif
        </div>
        @unless ($deposit['can_take'])
            <p class="fi-orders-muted" data-deposit-take-blocked>Заставу беруть при видачі: з цього замовлення ще нічого не видано. Видати річ можна на екрані «Видача й повернення», дією «Видати» в рядку броні.</p>
        @endunless
    @endif
</div>
