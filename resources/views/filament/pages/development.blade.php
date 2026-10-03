{{--
    docs/tasks/P-81-development-screen.md. Read-only: nothing here posts, and the file path is
    on every card because that is the answer to "how do I change this". An empty value is shown
    as empty (ADR 0030), never as 0 or a dash that pretends to be data. No comments inside
    HTML attributes, and no Tailwind utilities: the panel loads only `dev-` rules from
    resources/css/filament/development.css.
--}}
@php
    use App\Filament\Pages\Development as D;
    $catalogue = $this->catalogue;
    $dates = $catalogue->dates;
    $card = $this->openCard();
    $fmt = fn ($d) => $d?->format('d.m.Y');
@endphp

<x-filament-panels::page>
    @if ($catalogue->directoryMissing)
        <div class="dev-notice dev-notice-warn">
            Каталог карток <code>docs/tasks</code> не знайдено ({{ $catalogue->dir }}). Це не означає, що карток нуль: екран просто не має звідки їх прочитати.
        </div>
    @else
        @if ($dates === null)
            <div class="dev-notice">
                Комітів і дат не видно: файлу <code>docs/tasks/DATES.tsv</code> немає або він не читається.
                Зібрати його треба на хості, бо в контейнері немає git: <code>tools/task-dates.sh &gt; docs/tasks/DATES.tsv</code>.
            </div>
        @else
            <div class="dev-notice">
                Коміти, дати, агенти й тривалість — із <code>docs/tasks/DATES.tsv</code>,
                @if ($dates->builtAt)
                    зібрано {{ $dates->builtAt->format('d.m.Y H:i') }}@if ($dates->builtOn) на коміті <code>{{ $dates->builtOn }}</code>@endif.
                @else
                    час збирання у файлі не вказано.
                @endif
                Новіші коміти тут не видно, доки файл не зібрано знову.
            </div>
        @endif

        @if ($card === null && $this->cardId !== '')
            <div class="dev-notice dev-notice-warn">Картки <code>{{ $this->cardId }}</code> у каталозі немає.</div>
        @endif

        @if ($card !== null)
            @php $h = $card['history']; @endphp
            <p><a class="dev-link" href="{{ D::getUrl() }}">&larr; усі картки</a></p>
            <h2 class="dev-title">{{ $card['id'] }}: {{ $card['label'] }}</h2>
            <dl class="dev-facts">
                <div><dt>Статус</dt><dd>{{ $card['status'] }}</dd></div>
                <div><dt>Вид</dt><dd>{{ $card['kind'] }}</dd></div>
                <div><dt>Віха</dt><dd>{{ $card['milestone'] }}</dd></div>
                <div><dt>Виконавець (призначено)</dt><dd>{{ $card['executor'] }}</dd></div>
                <div class="dev-wide"><dt>Файл картки (змінювати тут)</dt><dd><code>{{ $card['path'] }}</code></dd></div>
            </dl>

            @if ($card['summary'])
                <p class="dev-summary">{{ $card['summary'] }}</p>
            @endif

            <h3 class="dev-sub">Залежності</h3>
            <div class="dev-two">
                <div>
                    <div class="dev-muted">Залежить від</div>
                    <ul class="dev-list">
                        @forelse ($card['dependsOn'] as $r)
                            <li>@if ($r['known'])<a class="dev-link" href="{{ $this->cardUrl($r['id']) }}">{{ $r['id'] }}</a> {{ $r['label'] }} <span class="dev-muted">{{ $r['status'] }}</span>@else {{ $r['id'] }} <span class="dev-muted">картки немає</span>@endif</li>
                        @empty
                            <li class="dev-muted">нічого</li>
                        @endforelse
                    </ul>
                </div>
                <div>
                    <div class="dev-muted">Чекає на цю картку</div>
                    <ul class="dev-list">
                        @forelse ($card['blocks'] as $r)
                            <li><a class="dev-link" href="{{ $this->cardUrl($r['id']) }}">{{ $r['id'] }}</a> {{ $r['label'] }} <span class="dev-muted">{{ $r['status'] }}</span></li>
                        @empty
                            <li class="dev-muted">ніхто</li>
                        @endforelse
                    </ul>
                </div>
            </div>

            @if ($card['decisions'] !== [])
                <h3 class="dev-sub">Рішення з рядка «Контекст»</h3>
                <ul class="dev-list">
                    @foreach ($card['decisions'] as $n)
                        @php $dec = $catalogue->decisions[$n] ?? null; @endphp
                        <li>ADR {{ $n }}@if ($dec && $dec['title']): {{ $dec['title'] }}@endif @if ($dec && $dec['path'])<code>{{ $dec['path'] }}</code>@endif
                            @php $others = array_values(array_diff($dec['cards'] ?? [], [$card['id']])); @endphp
                            @if ($others !== [])
                                <span class="dev-muted">· ще картки:</span>
                                @foreach ($others as $o)<a class="dev-link" href="{{ $this->cardUrl($o) }}">{{ $o }}</a> @endforeach
                            @endif
                        </li>
                    @endforeach
                </ul>
            @endif

            <h3 class="dev-sub">Коміти й дати <span class="dev-muted">(з git: можна перевірити)</span></h3>
            @if ($dates === null)
                <p class="dev-muted">Комітів не видно: немає файлу дат.</p>
            @elseif ($h === null)
                <p class="dev-muted">У файлі дат цієї картки немає.</p>
            @else
                <dl class="dev-facts">
                    <div><dt>Заведено</dt><dd>{{ $fmt($h['created']) }}</dd></div>
                    <div><dt>Закрито</dt><dd>{{ $fmt($h['closed']) }}</dd></div>
                    <div><dt>Комітів, що торкнулись картки</dt><dd>{{ $h['commits'] }}</dd></div>
                    <div class="dev-wide"><dt>Коміти з кодом</dt><dd>@foreach ($h['codeHashes'] as $hash)<code>{{ $hash }}</code> @endforeach</dd></div>
                </dl>
                <h3 class="dev-sub">Агенти й тривалість <span class="dev-muted">(самозвіт виконавця з трейлерів комітів: не перевіряється)</span></h3>
                @if ($h['work'] === null)
                    <p class="dev-muted">Рядок у файлі дат старого формату: трейлерів у ньому немає.</p>
                @else
                    <dl class="dev-facts">
                        <div class="dev-wide"><dt>Агенти</dt><dd>{{ implode(', ', $h['work']['agents']) }}</dd></div>
                        <div><dt>Тривалість</dt><dd>{{ D::duration($h['work']['seconds']) }}@if ($h['work']['unparsed'] !== []) {{ implode(', ', $h['work']['unparsed']) }}@endif</dd></div>
                    </dl>
                @endif
            @endif

            <h3 class="dev-sub">Повний текст</h3>
            <div class="dev-text">{{ $this->openCardHtml() }}</div>
        @else
            <div class="dev-filters">
                <label>Пошук <input type="search" class="dev-input" wire:model.live.debounce.300ms="search" placeholder="ID, ярлик, переказ"></label>
                <label>Вид
                    <select class="dev-input" wire:model.live="kind">
                        <option value="">усі</option>
                        @foreach ($this->kinds() as $v)<option value="{{ $v }}">{{ $v }}</option>@endforeach
                    </select>
                </label>
                <label>Статус
                    <select class="dev-input" wire:model.live="status">
                        <option value="">усі</option>
                        @foreach ($this->statuses() as $v)<option value="{{ $v }}">{{ $v }}</option>@endforeach
                    </select>
                </label>
            </div>

            @php $groups = $this->groups(); @endphp
            <p class="dev-muted">Показано карток: {{ array_sum(array_map('count', $groups)) }} із {{ count($catalogue->cards) }}.</p>

            @foreach ($groups as $milestone => $cards)
                <h2 class="dev-title">{{ $milestone === '' ? 'без віхи' : $milestone }} <span class="dev-muted">{{ count($cards) }}</span></h2>
                <table class="dev-table">
                    <thead><tr><th>Картка</th><th>Ярлик</th><th>Вид</th><th>Статус</th><th>Виконавець</th><th>Закрито</th></tr></thead>
                    <tbody>
                        @foreach ($cards as $c)
                            <tr>
                                <td class="dev-id"><a class="dev-link" href="{{ $this->cardUrl($c['id']) }}">{{ $c['id'] }}</a></td>
                                <td>@if ($c['label'] === '')<span class="dev-bad">ярлика не розібрано</span>@else{{ $c['label'] }}@endif
                                    @if ($c['summary'])<div class="dev-muted">{{ $c['summary'] }}</div>@endif</td>
                                <td>{{ $c['kind'] }}</td>
                                <td>{{ $c['status'] }}</td>
                                <td>{{ $c['executor'] }}</td>
                                <td>{{ $fmt($c['history']['closed'] ?? null) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            @endforeach
        @endif
    @endif
</x-filament-panels::page>
