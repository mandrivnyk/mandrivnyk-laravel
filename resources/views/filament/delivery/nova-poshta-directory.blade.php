{{--
    P-354. Read-only: the numbers of the same tables the command's --status reads. The warning is the class
    adm-np-warn (own file resources/css/filament/delivery/directory.css, no Tailwind utilities).
--}}
@php
    $s = $this->summary();
@endphp

<x-filament-panels::page>
    <div class="adm-np" data-np-state="{{ $s['state'] }}">
        <div class="{{ $s['state'] === 'fresh' ? 'adm-np-ok' : 'adm-np-warn' }}" data-np-banner>
            @if ($s['state'] === 'fresh')
                Довідник свіжий: міст {{ $s['cities'] }}, відділень {{ $s['branches'] }}, оновлено {{ $s['loaded'] }}.
            @elseif ($s['state'] === 'stale')
                Довідник застарів: оновлено {{ $s['loaded'] }}, це {{ $s['age_days'] }} дн. тому, а свіжим він лишається {{ $s['fresh_days'] }} дн. Міст {{ $s['cities'] }}, відділень {{ $s['branches'] }}.
            @else
                Довідника немає: міст {{ $s['cities'] }}, відділень {{ $s['branches'] }}.
            @endif
        </div>

        <dl class="adm-np-list">
            <dt>Міст</dt><dd data-np-cities>{{ $s['cities'] }}</dd>
            <dt>Відділень</dt><dd data-np-branches>{{ $s['branches'] }}</dd>
            <dt>Оновлено</dt><dd data-np-loaded>{{ $s['loaded'] ?? 'ніколи' }}</dd>
            <dt>Свіжий, днів</dt><dd data-np-fresh-days>{{ $s['fresh_days'] }}</dd>
            <dt>Застаріло міст</dt><dd data-np-stale>{{ $s['stale_cities'] }}</dd>
            @if ($s['stale_cities'] > 0)
                <dt>Найдавніші рядки від</dt><dd data-np-stale-since>{{ $s['stale_since'] }}</dd>
            @endif
        </dl>

        @if ($s['stale_cities'] > 0)
            <p class="adm-np-note">Нічний прогін пропускає місто, яке не відповіло, і лишає його колишні відділення на місці, а не стирає їх. Таких міст {{ $s['stale_cities'] }}, і їх рядки лежать з {{ $s['stale_since'] }}.</p>
        @endif

        @if ($s['state'] !== 'fresh')
            <p class="adm-np-note">Поки довідника немає або він застарів, оформлення замовлення просить місто й відділення простим текстом, і замовлення проходить. Оновлює його нічна команда <code>nova-poshta:load</code>.</p>
        @endif
    </div>
</x-filament-panels::page>
