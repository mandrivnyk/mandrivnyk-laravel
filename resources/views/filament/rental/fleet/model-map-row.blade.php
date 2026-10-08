{{--
    docs/tasks/P-133-model-map-screen.md. One sheet model: what it is, how many units it gives, and
    what each machine candidate is (published, variants, bookings). The candidate is only shown;
    "Перенести" fills the select below it and nothing is saved until "Зберегти".
    Inline styles only: the panel loads no Tailwind utilities. No comments inside HTML attributes.
--}}
<div style="margin-bottom: 0.5rem;">
    <strong>{{ $row['sheet'] }} / {{ $row['model'] }}</strong>
    @if (! empty($row['short_name_only']))
        <span> — без кількості в аркуші: дасть лише коротку назву, одиниць не створить</span>
    @else
        <span> — дасть одиниць: {{ $row['units'] }}</span>
    @endif
    @if (! empty($row['decided']))
        <div style="margin-top: 0.25rem; font-size: 0.875rem;">
            @if (! empty($row['product']['missing']))
                Зараз у файлі: товар {{ $row['product_id'] }} — у каталозі такого товару немає.
            @else
                Зараз у файлі: товар {{ $row['product']['id'] }} «{{ $row['product']['name'] }}» —
                {{ $row['product']['published'] ? 'опублікований' : 'НЕ опублікований' }},
                варіантів: {{ $row['product']['variants'] }},
                бронювань: {{ $row['product']['bookings'] }}.
            @endif
            <strong>За цим товаром уже заведено одиниць парку: {{ $row['existing_units'] }}.</strong>
            @if ($row['existing_units'] > 0)
                Зміна чи зняття зіставлення їх не видаляє: їх видаляють руками.
            @endif
        </div>
    @endif
    @forelse ($row['candidates'] ?? [] as $c)
        <div style="margin-top: 0.25rem; font-size: 0.875rem;">
            @if (! empty($c['missing']))
                Кандидат машини: товар {{ $c['id'] }} — у каталозі такого товару немає.
            @else
                Кандидат машини: товар {{ $c['id'] }} «{{ $c['name'] }}» —
                {{ $c['published'] ? 'опублікований' : 'НЕ опублікований' }},
                варіантів: {{ $c['variants'] }},
                бронювань: {{ $c['bookings'] }}.
                <button type="button" wire:click="takeCandidate('{{ $field }}', {{ $c['id'] }})"
                        style="text-decoration: underline; margin-left: 0.25rem;">Перенести у вибір</button>
            @endif
        </div>
    @empty
        @if (empty($row['decided']))
            <div style="margin-top: 0.25rem; font-size: 0.875rem;">Кандидата машина не знайшла.</div>
        @endif
    @endforelse
</div>
