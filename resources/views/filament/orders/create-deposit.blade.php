{{--
    P-149: the deposit under the lines of the form. Today's rule applied to the
    lines as typed; the template computes nothing. What was taken when the base
    variant has no price is said under each line (create-line), not repeated here.
--}}
@if ($deposit['full'] === null)
    <p class="fi-orders-muted">Оберіть товар і дати: тут зʼявиться застава за правилом.</p>
@else
    <dl class="fi-orders-facts" data-order-deposit-preview>
        <div><dt>Застава за правилом {{ $edit ? 'зараз' : '' }}</dt><dd>{{ $deposit['full'] }}</dd></div>
        <div><dt>З документом ({{ $deposit['percent'] }}%)</dt><dd>{{ $deposit['with_document'] }}</dd></div>
        <div><dt>Документи</dt><dd>{{ implode(', ', $deposit['documents']) }}</dd></div>
        <div><dt>Форми внеску</dt><dd>{{ implode(', ', $deposit['forms']) }}</dd></div>
    </dl>
@endif
@if ($edit)
    <p class="fi-orders-muted">Це правило на сьогодні. У вже збереженого замовлення лишається застава, з якою його створено; перерахунок зачіпає лише нові й змінені позиції.</p>
@endif
