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
            <strong>Це знімок, а не живе джерело.</strong>
            Характеристики прийшли з легасі імпортом (ADR 0029), тут їх лише видно: нічого не редагується.
            @if ($snapshotAt)
                Записи характеристик востаннє змінювалися {{ \Illuminate\Support\Carbon::parse($snapshotAt)->format('Y-m-d H:i') }}.
            @endif
            Звірка з легасі (<code>rental:catalogue:features:verify</code>) зараз недоступна: вона читає базу легасі, а та не запущена.
            Скільки збігається з легасі, цей екран не каже.
        </div>

        <p class="adm-attr-summary" data-attr-summary>
            Характеристик: <strong data-attr-total>{{ count($characteristics) }}</strong>.
            Типів товарів: <strong data-attr-types>{{ count($types) }}</strong>,
            звʼязків «тип — характеристика»: <strong data-attr-links>{{ $links }}</strong>.
        </p>

        <div class="adm-attr-switch">
            <button type="button" wire:click="show('list')" data-attr-look="list"
                    class="adm-attr-tab {{ $look === 'list' ? 'adm-attr-tab-on' : '' }}">Перелік характеристик</button>
            <button type="button" wire:click="show('types')" data-attr-look="types"
                    class="adm-attr-tab {{ $look === 'types' ? 'adm-attr-tab-on' : '' }}">За типами товарів</button>
        </div>

        @if ($look === 'list')
            <div class="adm-attr-note" data-attr-unused>
                <strong>Без жодного значення: {{ $withoutValue->count() }}.</strong>
                Це відповідь на питання «чи все перенеслось», а не вирок: чи так було в легасі, цей екран не перевіряє.
                {{ $containers->count() }} з них складені (див. нижче), у легасі в прокаті вони теж мали нуль значень;
                {{ $unused->count() }} — звичайні, до яких немає значень у жодному товарі:
                @foreach ($unused as $a)
                    «{{ $a['name'] }}» (<code>{{ $a['code'] }}</code>){{ $loop->last ? '.' : ',' }}
                @endforeach
                Такі рядки позначені в переліку.
            </div>
            <div class="adm-attr-note" data-attr-containers>
                <strong>Складені характеристики ({{ $containers->count() }}).</strong>
                Розмір на кшталт «2,1 × 2,1 м» складається з кількох довжин. У легасі прокату складені типи (2d, 3d) не мали жодного
                значення: габарити там уже розкладені на окремі довжини, і в P-95 складена характеристика зведена до одного виміру
                із складовими. Сама складена нічого не зберігає, тому її «товарів» — 0 за правилом, а число в дужках —
                скільки товарів мають значення хоча б однієї її складової. Це не поламаний рядок.
            </div>

            <table class="adm-attr-table adm-rows" data-attr-list>
                <thead>
                    <tr>
                        <th>Назва</th>
                        <th>Код</th>
                        <th>Тип значення</th>
                        <th>Одиниця</th>
                        <th class="adm-attr-num">У скількох типах</th>
                        <th class="adm-attr-num">На скількох товарах</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($characteristics as $a)
                        <tr data-attr-row="{{ $a['id'] }}"
                            @if ($a['products'] === 0) data-attr-empty="{{ $a['isContainer'] ? 'container' : 'unused' }}" @endif>
                            <td>
                                {{ $a['name'] }}
                                @if ($a['isContainer'])
                                    <span class="adm-attr-tag">складена, складових: {{ $a['components'] }}</span>
                                @endif
                                @if ($a['parentName'])
                                    <span class="adm-attr-sub">складова «{{ $a['parentName'] }}», № {{ $a['componentIndex'] }}</span>
                                @endif
                            </td>
                            <td><code>{{ $a['code'] }}</code></td>
                            <td>{{ $a['typeLabel'] }}</td>
                            <td>{{ $a['unit'] ?? '—' }}</td>
                            <td class="adm-attr-num" data-attr-types-count>{{ $a['types'] }}</td>
                            <td class="adm-attr-num" data-attr-products-count>
                                {{ $a['products'] }}
                                @if ($a['isContainer'])
                                    <span class="adm-attr-sub">(складові: {{ $a['componentProducts'] }})</span>
                                @elseif ($a['products'] === 0)
                                    <span class="adm-attr-tag adm-attr-tag-warn">жодного значення</span>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @else
            <p class="adm-attr-hint">
                Тип товару — вісь, за якою складається набір характеристик (ADR 0022); порядок — той, у якому їх показує форма товару
                цього типу. Одна характеристика може стояти в кількох типах, тому звʼязків більше, ніж характеристик.
            </p>
            @foreach ($types as $type)
                <section class="adm-attr-type" data-attr-type="{{ $type['id'] }}">
                    <h3 class="adm-attr-type-title">
                        {{ $type['name'] }}
                        <span class="adm-attr-sub">товарів: <span data-attr-type-products>{{ $type['products'] }}</span>,
                            характеристик: <span data-attr-type-count>{{ count($type['attributes']) }}</span></span>
                    </h3>
                    <table class="adm-attr-table adm-rows">
                        <thead>
                            <tr>
                                <th class="adm-attr-num">№</th>
                                <th>Назва</th>
                                <th>Код</th>
                                <th>Тип значення</th>
                                <th>Одиниця</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($type['attributes'] as $a)
                                <tr data-attr-link="{{ $type['id'] }}-{{ $a['id'] }}">
                                    <td class="adm-attr-num">{{ $loop->iteration }}</td>
                                    <td>
                                        {{ $a['name'] }}
                                        @if ($a['isContainer'])
                                            <span class="adm-attr-tag">складена</span>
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
