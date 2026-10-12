{{--
    P-86: the preview under one line of the order-creation form. Everything here
    is read from the presenter (RentalQuote, BookingConflicts); the template
    computes nothing. P-150: the empty-line hint is said by the first line only. A conflict is shown, never a reason to refuse (ADR 0010).
    P-194: next to a shown conflict, a button; only its press writes lost demand, the rendering writes nothing.
--}}
@if (! empty($fleetWarning))
    <p class="fi-orders-create-warning" data-line-in-fleet>{{ $fleetWarning }}</p>
@endif
@if ($line === null)
    @if ($first)
        <p class="fi-orders-muted">Оберіть товар і дати: тут зʼявиться ціна.</p>
    @endif
@else
    <dl class="fi-orders-facts">
        <div><dt>Оплачувані дні</dt><dd>{{ $line['billed_days'] }}@if ($line['weekend']) (вихідні)@endif</dd></div>
        <div><dt>Ціна за одиницю</dt><dd>{{ $line['unit'] }}</dd></div>
        <div><dt>Сума позиції</dt><dd>{{ $line['total'] }}</dd></div>
        <div><dt>Застава за позицію{{ $line['deposit_stored'] ? ' (збережена)' : '' }}</dt><dd data-line-deposit>{{ $line['deposit'] ?? 'невідомо' }}</dd></div>
        @if ($line['deposit_today'] !== null)
            <div><dt>За правилом сьогодні</dt><dd data-line-deposit-today>{{ $line['deposit_today'] }}</dd></div>
        @endif
    </dl>
    @if ($line['deposit_note'])
        <p class="fi-orders-muted" data-line-deposit-note>{{ $line['deposit_note'] }}</p>
    @endif
    @if ($line['not_priced'])
        <p class="fi-orders-create-warning">{{ $notPriced }}</p>
    @endif
    @if ($line['conflicts'] !== [])
        <div class="fi-orders-create-warning" data-order-conflict>
            <strong>На ці дати цей товар уже зайнятий:</strong>
            <ul>
                @foreach ($line['conflicts'] as $conflict)
                    <li>{{ $conflict }}</li>
                @endforeach
            </ul>
            <span>{{ $hint }}</span>
            <div data-lost-demand-offer>
                @if (in_array($line['lost']['key'], $recorded ?? [], true))
                    <span data-lost-demand-done>Записано як втрачений попит.</span>
                @else
                    <button type="button" class="fi-btn" data-lost-demand-button wire:click="recordLostDemand({{ $line['lost']['product_id'] }}, '{{ $line['lost']['from'] }}', '{{ $line['lost']['to'] }}', {{ $line['lost']['quantity'] }})" wire:loading.attr="disabled" wire:target="recordLostDemand">Записати як втрачений попит</button>
                @endif
            </div>
        </div>
    @endif
@endif
