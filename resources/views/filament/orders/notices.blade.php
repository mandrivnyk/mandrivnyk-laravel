{{-- P-382: whether the managers were told, above the list, where a person looks without knowing of any request. --}}
<p class="fi-orders-muted" data-notices="{{ $standing['reading'] }}">
    @if ($standing['reading'] === 'ok')
        {{ __('Не повідомлено: 0') }}
    @else
        @if ($standing['undelivered'] > 0)
            {{ __('Не повідомлено: :n.', ['n' => $standing['undelivered']]) }}
        @endif
        @if ($standing['reading'] === 'unknown')
            {{ __('Невідомо: :n (не пробували: :a, ще надсилається: :b).', ['n' => $standing['not_tried'] + $standing['being_sent'], 'a' => $standing['not_tried'], 'b' => $standing['being_sent']]) }}
        @endif
    @endif
</p>
