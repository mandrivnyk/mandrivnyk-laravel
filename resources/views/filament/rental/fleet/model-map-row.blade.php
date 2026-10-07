{{--
    docs/tasks/P-133-model-map-screen.md. One sheet model: what it is, how many units it gives, and
    what each machine candidate is (published, variants, bookings). The candidate is only shown;
    "Перенести" fills the select below it and nothing is saved until "Зберегти".
    Inline styles only: the panel loads no Tailwind utilities. No comments inside HTML attributes.
--}}
<div style="margin-bottom: 0.5rem;">
    <strong>{{ $row['sheet'] }} / {{ $row['model'] }}</strong>
    <span> — дасть одиниць: {{ $row['units'] }}</span>
    @forelse ($row['candidates'] as $c)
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
        <div style="margin-top: 0.25rem; font-size: 0.875rem;">Кандидата машина не знайшла.</div>
    @endforelse
</div>
