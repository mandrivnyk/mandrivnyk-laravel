{{-- P-382: whether the managers were told, above the list, where a person looks without knowing of any request. --}}
<p class="fi-orders-muted" data-notices="{{ $standing['reading'] }}">
    @if ($standing['reading'] === 'ok')
        Не повідомлено: 0
    @else
        @if ($standing['undelivered'] > 0)
            Не повідомлено: {{ $standing['undelivered'] }}.
        @endif
        @if ($standing['reading'] === 'unknown')
            Невідомо: {{ $standing['not_tried'] + $standing['being_sent'] }}
            (не пробували: {{ $standing['not_tried'] }}, ще надсилається: {{ $standing['being_sent'] }}).
        @endif
    @endif
</p>
