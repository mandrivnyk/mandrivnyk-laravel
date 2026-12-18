{{--
    docs/tasks/P-301-the-dictionary-of-attributes-has-no-screen.md. READ-ONLY: not a button here writes anything; the two
    buttons of the switch only change which look is drawn. No Tailwind utilities (the panel does not load them), no
    comments inside HTML attributes; the classes are `adm-attr-*` from resources/css/filament/rental/catalogue-attributes.css.
    Both tables carry `adm-rows` (ADR 0032); the grid of the lists is the owner's setting and is read by the layout, not here.
--}}
@php
    $unused = collect($characteristics)->filter(fn ($a) => $a['products'] === 0 && ! $a['isContainer'])->values();
    $containers = collect($characteristics)->filter(fn ($a) => $a['isContainer'])->values();
    $withoutValue = collect($characteristics)->filter(fn ($a) => $a['products'] === 0)->values();
    $links = collect($types)->sum(fn ($t) => count($t['attributes']));
@endphp

<x-filament-panels::page>
    <div class="adm-attr">
        <div class="adm-attr-notice" data-attr-snapshot>
            <strong>{{ __('Це знімок, а не живе джерело.') }}</strong>
            {{ __('Характеристики прийшли з легасі імпортом (ADR 0029), тут їх лише видно: нічого не редагується.') }}
            @if ($snapshotAt)
                {{ __('Записи характеристик востаннє змінювалися :v1.', ['v1' => \Illuminate\Support\Carbon::parse($snapshotAt)->format('Y-m-d H:i')]) }}
            @endif
            {{ __('Звірка з легасі (') }}<code>rental:catalogue:features:verify</code>{{ __(') зараз недоступна: вона читає базу легасі, а та не запущена. Скільки збігається з легасі, цей екран не каже.') }}
        </div>

        <p class="adm-attr-summary" data-attr-summary>
            {{ __('Характеристик:') }} <strong data-attr-total>{{ count($characteristics) }}</strong>{{ __('. Типів товарів:') }} <strong data-attr-types>{{ count($types) }}</strong>{{ __(', звʼязків «тип — характеристика»:') }} <strong data-attr-links>{{ $links }}</strong>.
        </p>

        <div class="adm-attr-switch">
            <button type="button" wire:click="show('list')" data-attr-look="list"
                    class="adm-attr-tab {{ $look === 'list' ? 'adm-attr-tab-on' : '' }}">{{ __('Перелік характеристик') }}</button>
            <button type="button" wire:click="show('types')" data-attr-look="types"
                    class="adm-attr-tab {{ $look === 'types' ? 'adm-attr-tab-on' : '' }}">{{ __('За типами товарів') }}</button>
        </div>

        @if ($look === 'list')
            <div class="adm-attr-note" data-attr-unused>
                <strong>{{ __('Без жодного значення: :v1.', ['v1' => $withoutValue->count()]) }}</strong>
                {{ __('Це відповідь на питання «чи все перенеслось», а не вирок: чи так було в легасі, цей екран не перевіряє. :v1 з них складені (див. нижче), у легасі в прокаті вони теж мали нуль значень; :v2 — звичайні, до яких немає значень у жодному товарі:', ['v1' => $containers->count(), 'v2' => $unused->count()]) }}
                @foreach ($unused as $a)
                    «{{ $a['name'] }}» (<code>{{ $a['code'] }}</code>){{ $loop->last ? '.' : ',' }}
                @endforeach
                {{ __('Такі рядки позначені в переліку.') }}
            </div>
            <div class="adm-attr-note" data-attr-containers>
                <strong>{{ __('Складені характеристики (:v1).', ['v1' => $containers->count()]) }}</strong>
                {{ __('Розмір на кшталт «2,1 × 2,1 м» складається з кількох довжин. У легасі прокату складені типи (2d, 3d) не мали жодного значення: габарити там уже розкладені на окремі довжини, і в P-95 складена характеристика зведена до одного виміру із складовими. Сама складена нічого не зберігає, тому її «товарів» — 0 за правилом, а число в дужках — скільки товарів мають значення хоча б однієї її складової. Це не поламаний рядок.') }}
            </div>

            <table class="adm-attr-table adm-rows" data-attr-list>
                <thead>
                    <tr>
                        <th>{{ __('Назва') }}</th>
                        <th>{{ __('Код') }}</th>
                        <th>{{ __('Тип значення') }}</th>
                        <th>{{ __('Одиниця') }}</th>
                        <th class="adm-attr-num">{{ __('У скількох типах') }}</th>
                        <th class="adm-attr-num">{{ __('На скількох товарах') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($characteristics as $a)
                        <tr data-attr-row="{{ $a['id'] }}"
                            @if ($a['products'] === 0) data-attr-empty="{{ $a['isContainer'] ? 'container' : 'unused' }}" @endif>
                            <td>
                                {{ $a['name'] }}
                                @if ($a['isContainer'])
                                    <span class="adm-attr-tag">{{ __('складена, складових: :v1', ['v1' => $a['components']]) }}</span>
                                @endif
                                @if ($a['parentName'])
                                    <span class="adm-attr-sub">{{ __('складова «:v1», № :v2', ['v1' => $a['parentName'], 'v2' => $a['componentIndex']]) }}</span>
                                @endif
                            </td>
                            <td><code>{{ $a['code'] }}</code></td>
                            <td>{{ $a['typeLabel'] }}</td>
                            <td>{{ $a['unit'] ?? '—' }}</td>
                            <td class="adm-attr-num" data-attr-types-count>{{ $a['types'] }}</td>
                            <td class="adm-attr-num" data-attr-products-count>
                                {{ $a['products'] }}
                                @if ($a['isContainer'])
                                    <span class="adm-attr-sub">{{ __('(складові: :v1)', ['v1' => $a['componentProducts']]) }}</span>
                                @elseif ($a['products'] === 0)
                                    <span class="adm-attr-tag adm-attr-tag-warn">{{ __('жодного значення') }}</span>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @else
            <p class="adm-attr-hint">
                {{ __('Тип товару — вісь, за якою складається набір характеристик (ADR 0022); порядок — той, у якому їх показує форма товару цього типу. Одна характеристика може стояти в кількох типах, тому звʼязків більше, ніж характеристик.') }}
            </p>
            @foreach ($types as $type)
                <section class="adm-attr-type" data-attr-type="{{ $type['id'] }}">
                    <h3 class="adm-attr-type-title">
                        {{ $type['name'] }}
                        <span class="adm-attr-sub">{{ __('товарів:') }} <span data-attr-type-products>{{ $type['products'] }}</span>{{ __(', характеристик:') }} <span data-attr-type-count>{{ count($type['attributes']) }}</span></span>
                    </h3>
                    <table class="adm-attr-table adm-rows">
                        <thead>
                            <tr>
                                <th class="adm-attr-num">№</th>
                                <th>{{ __('Назва') }}</th>
                                <th>{{ __('Код') }}</th>
                                <th>{{ __('Тип значення') }}</th>
                                <th>{{ __('Одиниця') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($type['attributes'] as $a)
                                <tr data-attr-link="{{ $type['id'] }}-{{ $a['id'] }}">
                                    <td class="adm-attr-num">{{ $loop->iteration }}</td>
                                    <td>
                                        {{ $a['name'] }}
                                        @if ($a['isContainer'])
                                            <span class="adm-attr-tag">{{ __('складена') }}</span>
                                        @endif
                                    </td>
                                    <td><code>{{ $a['code'] }}</code></td>
                                    <td>{{ $a['typeLabel'] }}</td>
                                    <td>{{ $a['unit'] ?? '—' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </section>
            @endforeach
        @endif
    </div>
</x-filament-panels::page>
