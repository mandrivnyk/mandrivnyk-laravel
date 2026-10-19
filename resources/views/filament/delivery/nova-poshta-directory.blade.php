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
            @elseif ($s['state'] === 'partial')
                Довідник неповний: останнє завантаження не отримало відповіді на {{ $s['pages_failed'] }} стор. Міст {{ $s['cities'] }}, відділень {{ $s['branches'] }}, воно було {{ $s['loaded'] }}. Останнє повне: {{ $s['full_loaded'] ?? 'ніколи' }}.
            @elseif ($s['state'] === 'stale')
                Довідник застарів: оновлено {{ $s['loaded'] }}, це {{ $s['age_days'] }} дн. тому, а свіжим він лишається {{ $s['fresh_days'] }} дн. Міст {{ $s['cities'] }}, відділень {{ $s['branches'] }}.
            @else
                Довідника немає: міст {{ $s['cities'] }}, відділень {{ $s['branches'] }}.
            @endif
        </div>

        <dl class="adm-np-list">
            <dt>Міст</dt><dd data-np-cities>{{ $s['cities'] }}</dd>
            <dt>Відділень</dt><dd data-np-branches>{{ $s['branches'] }}</dd>
            <dt>Оновлено ({{ \App\Modules\Rental\ShopTime::zone() }})</dt><dd data-np-loaded>{{ $s['loaded'] ?? 'ніколи' }}</dd>
            <dt>Останнє повне завантаження ({{ \App\Modules\Rental\ShopTime::zone() }})</dt><dd data-np-full-loaded>{{ $s['full_loaded'] ?? 'ніколи' }}</dd>
            <dt>Сторінок без відповіді в останньому</dt><dd data-np-pages-failed>{{ $s['pages_failed'] }}</dd>
            <dt>Свіжий, днів</dt><dd data-np-fresh-days>{{ $s['fresh_days'] }}</dd>
            <dt>Застаріло міст</dt><dd data-np-stale>{{ $s['stale_cities'] }}</dd>
            @if ($s['stale_cities'] > 0)
                <dt>Найдавніші рядки від ({{ \App\Modules\Rental\ShopTime::zone() }})</dt><dd data-np-stale-since>{{ $s['stale_since'] }}</dd>
            @endif
        </dl>

        @if ($s['stale_cities'] > 0)
            <p class="adm-np-note">Нічний прогін пропускає місто, яке не відповіло, і лишає його колишні відділення на місці, а не стирає їх. Таких міст {{ $s['stale_cities'] }}, і їх рядки лежать з {{ $s['stale_since'] }}.</p>
        @endif

        @if ($s['pages_failed'] > 0)
            <p class="adm-np-warn" data-np-missed>
                Останнє завантаження не отримало відповіді на {{ $s['pages_failed'] }} стор.: {{ $s['pages_text'] }}@if ($s['pages_not_shown'] > 0) і ще {{ $s['pages_not_shown'] }} не показано @endif.
            </p>
            <dl class="adm-np-list" data-np-why>
                @foreach ($s['why'] as $w)
                    <dt>{{ $w['reason'] }}</dt><dd>{{ $w['pages'] }}</dd>
                @endforeach
            </dl>
            <p class="adm-np-note">Сторінка, що не відповіла, нічого не стирає: колишні відділення лишаються. Тож відділення, яке перевізник справді закрив, не зникне з довідника, доки не пройде повне завантаження. Повторіть <code>nova-poshta:load</code>: збої випадкові, і повтор зазвичай допомагає.</p>
        @endif

        @if (! in_array($s['state'], ['fresh', 'partial'], true))
            <p class="adm-np-note">Поки довідника немає або він застарів, оформлення замовлення просить місто й відділення простим текстом, і замовлення проходить. Оновлює його нічна команда <code>nova-poshta:load</code>.</p>
        @endif
    </div>
</x-filament-panels::page>
