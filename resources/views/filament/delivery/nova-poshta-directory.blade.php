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
                {{ __('Довідник свіжий: міст :cities, відділень :branches, оновлено :loaded.', ['cities' => $s['cities'], 'branches' => $s['branches'], 'loaded' => $s['loaded']]) }}
            @elseif ($s['state'] === 'partial')
                {{ __('Довідник неповний: останнє завантаження не отримало відповіді на :pages стор. Міст :cities, відділень :branches, воно було :loaded. Останнє повне: :full.', ['pages' => $s['pages_failed'], 'cities' => $s['cities'], 'branches' => $s['branches'], 'loaded' => $s['loaded'], 'full' => $s['full_loaded'] ?? __('ніколи')]) }}
            @elseif ($s['state'] === 'stale')
                {{ __('Довідник застарів: оновлено :loaded, це :age дн. тому, а свіжим він лишається :fresh дн. Міст :cities, відділень :branches.', ['loaded' => $s['loaded'], 'age' => $s['age_days'], 'fresh' => $s['fresh_days'], 'cities' => $s['cities'], 'branches' => $s['branches']]) }}
            @else
                {{ __('Довідника немає: міст :cities, відділень :branches.', ['cities' => $s['cities'], 'branches' => $s['branches']]) }}
            @endif
        </div>

        <dl class="adm-np-list">
            <dt>{{ __('Міст') }}</dt><dd data-np-cities>{{ $s['cities'] }}</dd>
            <dt>{{ __('Відділень') }}</dt><dd data-np-branches>{{ $s['branches'] }}</dd>
            <dt>{{ __('Оновлено (:zone)', ['zone' => \App\Modules\Rental\ShopTime::zone()]) }}</dt><dd data-np-loaded>{{ $s['loaded'] ?? __('ніколи') }}</dd>
            <dt>{{ __('Останнє повне завантаження (:zone)', ['zone' => \App\Modules\Rental\ShopTime::zone()]) }}</dt><dd data-np-full-loaded>{{ $s['full_loaded'] ?? __('ніколи') }}</dd>
            <dt>{{ __('Сторінок без відповіді в останньому') }}</dt><dd data-np-pages-failed>{{ $s['pages_failed'] }}</dd>
            <dt>{{ __('Свіжий, днів') }}</dt><dd data-np-fresh-days>{{ $s['fresh_days'] }}</dd>
            <dt>{{ __('Застаріло міст') }}</dt><dd data-np-stale>{{ $s['stale_cities'] }}</dd>
            @if ($s['stale_cities'] > 0)
                <dt>{{ __('Найдавніші рядки від (:zone)', ['zone' => \App\Modules\Rental\ShopTime::zone()]) }}</dt><dd data-np-stale-since>{{ $s['stale_since'] }}</dd>
            @endif
        </dl>

        @if ($s['stale_cities'] > 0)
            <p class="adm-np-note">{{ __('Нічний прогін пропускає місто, яке не відповіло, і лишає його колишні відділення на місці, а не стирає їх. Таких міст :count, і їх рядки лежать з :since.', ['count' => $s['stale_cities'], 'since' => $s['stale_since']]) }}</p>
        @endif

        @if ($s['pages_failed'] > 0)
            <p class="adm-np-warn" data-np-missed>
                {{ __('Останнє завантаження не отримало відповіді на :pages стор.: :text', ['pages' => $s['pages_failed'], 'text' => $s['pages_text']]) }}@if ($s['pages_not_shown'] > 0) {{ __('і ще :count не показано', ['count' => $s['pages_not_shown']]) }} @endif.
            </p>
            <dl class="adm-np-list" data-np-why>
                @foreach ($s['why'] as $w)
                    <dt>{{ $w['reason'] }}</dt><dd>{{ $w['pages'] }}</dd>
                @endforeach
            </dl>
            <p class="adm-np-note">{{ __('Сторінка, що не відповіла, нічого не стирає: колишні відділення лишаються. Тож відділення, яке перевізник справді закрив, не зникне з довідника, доки не пройде повне завантаження. Повторіть') }} <code>nova-poshta:load</code>{{ __(': збої випадкові, і повтор зазвичай допомагає.') }}</p>
        @endif

        @if (! in_array($s['state'], ['fresh', 'partial'], true))
            <p class="adm-np-note">{{ __('Поки довідника немає або він застарів, оформлення замовлення просить місто й відділення простим текстом, і замовлення проходить. Оновлює його нічна команда') }} <code>nova-poshta:load</code>.</p>
        @endif
    </div>
</x-filament-panels::page>
