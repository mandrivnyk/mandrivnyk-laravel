{{--
    docs/tasks/P-133-model-map-screen.md. One sheet model: what it is, how many units it gives, and
    what each machine candidate is (published, variants, bookings). The candidate is only shown;
    "Перенести" fills the select below it and nothing is saved until "Зберегти".
    Inline styles only: the panel loads no Tailwind utilities. No comments inside HTML attributes.
--}}
<div style="margin-bottom: 0.5rem;">
    <strong>{{ $row['sheet'] }} / {{ $row['model'] }}</strong>
    @if (! empty($row['short_name_only']))
        <span> {{ __('— без кількості в аркуші: дасть лише коротку назву, одиниць не створить') }}</span>
    @else
        <span> {{ __('— дасть одиниць: :v1', ['v1' => $row['units']]) }}</span>
    @endif
    @if (! empty($row['decided']))
        <div style="margin-top: 0.25rem; font-size: 0.875rem;">
            @if (! empty($row['product']['missing']))
                {{ __('Зараз у файлі: товар :v1 — у каталозі такого товару немає.', ['v1' => $row['product_id']]) }}
            @else
                {{ __('Зараз у файлі: товар :v1 «:v2» —', ['v1' => $row['product']['id'], 'v2' => $row['product']['name']]) }}
                {{ $row['product']['published'] ? __('опублікований') : __('НЕ опублікований') }}{{ __(', варіантів: :v1, бронювань: :v2.', ['v1' => $row['product']['variants'], 'v2' => $row['product']['bookings']]) }}
            @endif
            <strong>{{ __('За цим товаром уже заведено одиниць парку: :v1.', ['v1' => $row['existing_units']]) }}</strong>
            @if ($row['existing_units'] > 0)
                {{ __('Зміна чи зняття зіставлення їх не видаляє: їх видаляють руками.') }}
            @endif
        </div>
    @endif
    @forelse ($row['candidates'] ?? [] as $c)
        <div style="margin-top: 0.25rem; font-size: 0.875rem;">
            @if (! empty($c['missing']))
                {{ __('Кандидат машини: товар :v1 — у каталозі такого товару немає.', ['v1' => $c['id']]) }}
            @else
                {{ __('Кандидат машини: товар :v1 «:v2» —', ['v1' => $c['id'], 'v2' => $c['name']]) }}
                {{ $c['published'] ? __('опублікований') : __('НЕ опублікований') }}{{ __(', варіантів: :v1, бронювань: :v2.', ['v1' => $c['variants'], 'v2' => $c['bookings']]) }}
                <button type="button" wire:click="takeCandidate('{{ $field }}', {{ $c['id'] }})"
                        style="text-decoration: underline; margin-left: 0.25rem;">{{ __('Перенести у вибір') }}</button>
            @endif
        </div>
    @empty
        @if (empty($row['decided']))
            <div style="margin-top: 0.25rem; font-size: 0.875rem;">{{ __('Кандидата машина не знайшла.') }}</div>
        @endif
    @endforelse
</div>
