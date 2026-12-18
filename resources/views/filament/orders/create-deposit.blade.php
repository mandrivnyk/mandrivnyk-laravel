{{--
    P-149: the deposit under the lines of the form. The template computes nothing.
    P-152: on the create form it is today's rule on the lines as typed; on the edit
    form a saved line counts at the deposit written in the order, a new or changed
    one at today's rule, and where today's rule would give another total it is said
    beside, not merged. What was taken when the base variant has no price is said
    under each line (create-line), not repeated here.
--}}
@if ($deposit['full'] === null)
    <p class="fi-orders-muted">{{ __('Оберіть товар і дати: тут зʼявиться застава за правилом.') }}</p>
@else
    <dl class="fi-orders-facts" data-order-deposit-preview>
        <div><dt>{{ $edit ? __('Застава замовлення') : __('Застава за правилом') }}</dt><dd data-deposit-full>{{ $deposit['full'] }}</dd></div>
        @if ($deposit['today_full'] !== null)
            <div><dt>{{ __('За правилом сьогодні вийшло б') }}</dt><dd data-deposit-today>{{ $deposit['today_full'] }}</dd></div>
        @endif
        <div><dt>{{ __('З документом (:p%)', ['p' => $deposit['percent']]) }}</dt><dd>{{ $deposit['with_document'] }}</dd></div>
        <div><dt>{{ __('Документи') }}</dt><dd>{{ implode(', ', $deposit['documents']) }}</dd></div>
        <div><dt>{{ __('Форми внеску') }}</dt><dd>{{ implode(', ', $deposit['forms']) }}</dd></div>
    </dl>
@endif
@if ($edit)
    <p class="fi-orders-muted" data-deposit-edit-note>{{ __('Збережені позиції показують заставу, записану в замовленні, і зберігання її не міняє. Нові й змінені позиції рахуються за правилом на сьогодні: саме їх буде записано.') }}{{ $deposit['own_terms'] ? ' '.__('Частка й переліки документів та форм — ті, з якими замовлення створено.') : ' '.__('Для цього замовлення умови не записані, тому частка й переліки — за правилом на сьогодні.') }}</p>
@endif
