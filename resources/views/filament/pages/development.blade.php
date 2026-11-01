{{--
    docs/tasks/P-81-development-screen.md. Read-only: nothing here posts, and the file path is
    on every card because that is the answer to "how do I change this". An empty value is shown
    as empty (ADR 0030), never as 0 or a dash that pretends to be data. No comments inside
    HTML attributes, and no Tailwind utilities: the panel loads only `dev-` rules from
    resources/css/filament/development.css.
--}}
@php
    use App\Filament\Pages\Development as D;
    use App\Support\Docs\RepoLinks;
    use App\Support\Docs\TestCorpus;
    $catalogue = $this->catalogue;
    $dates = $catalogue->dates;
    $datesChoice = $this->datesChoice();
    $card = $this->openCard();
    $fmt = fn ($d) => $d?->format('d.m.Y');
@endphp

{{-- P-585: `nested` - this page has subheadings that belong under their section («Усі картки» holds the
     milestones), and the contents must show that instead of standing them side by side. The other two pages
     with a contents keep the flat list they had. --}}
<x-filament-panels::page data-toc="nested">
    @if ($catalogue->directoryMissing)
        <div class="dev-notice dev-notice-warn">
            Каталог карток <code>docs/tasks</code> не знайдено ({{ $catalogue->dir }}). Це не означає, що карток нуль: екран просто не має звідки їх прочитати.
        </div>
    @else
        {{-- P-373: the lag of the copy in GitHub, as a number and a sentence; zero reads as fine, "unknown" is not zero. --}}
        @php $unpushed = $this->unpushed; @endphp
        <div class="{{ $unpushed->state === 'fresh' ? 'dev-notice' : 'dev-notice dev-notice-warn' }}" data-unpushed="{{ $unpushed->state }}">
            {{ $unpushed->sentence() }}
        </div>

        {{-- P-374: holes declared in borrowed code, from the last deps:audit; only a measured zero reads as fine. --}}
        @php [$depsVerdict, $depsSentence] = $this->dependencies; @endphp
        <div class="{{ $depsVerdict === 'ok' ? 'dev-notice' : 'dev-notice dev-notice-warn' }}" data-dependencies="{{ $depsVerdict }}">
            {{ $depsSentence }}
        </div>

        {{-- P-408: the ways out, by the presence of their values alone. Nothing here connects anywhere, so the word for a working channel is not used: the check by connection is "not done" for every row. --}}
        <section class="dev-channels" data-channels>
            <h2 class="dev-title">Канали назовні</h2>
            <p class="dev-muted" data-channels-note>Показано лише, чи задано значення в <code>.env</code>; самих значень екран не бачить і не показує. Зв’язком канали не перевіряли (ні пінгу, ні тестового повідомлення), тому слова «працює» тут немає навмисно: «налаштований» означає «значення є», а не «відповідає».</p>
            <ul class="dev-list">
                @foreach ($this->channels as $ch)
                    <li data-channel="{{ $ch->key }}" data-channel-state="{{ $ch->state }}" data-channel-check="{{ \App\Support\Docs\OutwardChannels::UNCHECKED }}">
                        <strong>{{ $ch->title }}</strong>: <span class="{{ $ch->configured() ? '' : 'dev-bad' }}">{{ $ch->stateWord() }}</span>;
                        {{ \App\Support\Docs\OutwardChannels::checkWord() }}.
                        <span class="dev-muted">{{ $ch->sentence() }}</span>
                    </li>
                @endforeach
            </ul>
        </section>

        {{-- M-14: the button rebuilds the commit data into storage/app and never into the repository. --}}
        @if ($dates === null)
            <div class="dev-notice">
                Комітів і дат не видно: файлу <code>docs/tasks/DATES.tsv</code> немає або він не читається.
                Зібрати його можна кнопкою нижче або на хості: <code>tools/task-dates.sh &gt; docs/tasks/DATES.tsv</code>.
                <button type="button" class="dev-refresh" wire:click="refreshDates" wire:loading.attr="disabled" wire:target="refreshDates">Оновити дані про коміти</button>
                <span class="dev-refresh-busy" wire:loading wire:target="refreshDates">збираю…</span>
            </div>
        @else
            <div class="dev-notice">
                Коміти, дати, агенти й тривалість — із <code>{{ $datesChoice->label }}</code>,
                @if ($dates->builtAt)
                    зібрано {{ \App\Modules\Rental\ShopTime::format($dates->builtAt) }}@if ($dates->builtOn) на коміті <code>{{ $dates->builtOn }}</code>@endif.
                @else
                    час збирання у файлі не вказано.
                @endif
                Новіші коміти тут не видно, доки файл не зібрано знову.
                <button type="button" class="dev-refresh" wire:click="refreshDates" wire:loading.attr="disabled" wire:target="refreshDates">Оновити дані про коміти</button>
                <span class="dev-refresh-busy" wire:loading wire:target="refreshDates">збираю…</span>
            </div>
        @endif

        @if ($card === null && $this->cardId !== '')
            <div class="dev-notice dev-notice-warn">Картки <code>{{ $this->cardId }}</code> у каталозі немає.</div>
        @endif

        @if ($card !== null)
            @php $h = $card['history']; @endphp
            <p><a class="dev-link" href="{{ $this->backUrl($card) }}">&larr; усі картки</a></p>
            <h2 class="dev-title">{{ $card['id'] }}: <span data-card-text>{{ $card['label'] }}</span></h2>
            <dl class="dev-facts">
                <div><dt>Статус</dt><dd>{{ $card['status'] }}</dd></div>
                <div><dt>Вид</dt><dd>{{ $card['kind'] }}</dd></div>
                <div><dt>Віха</dt><dd>{{ $card['milestone'] }}</dd></div>
                <div><dt>Виконавець (призначено)</dt><dd>{{ $card['executor'] }}</dd></div>
                <div class="dev-wide"><dt>Файл картки (змінювати тут)</dt><dd>@if ($url = RepoLinks::file($card['path']))<a class="dev-link" href="{{ $url }}" target="_blank" rel="noopener"><code>{{ $card['path'] }}</code></a>@else<code>{{ $card['path'] }}</code>@endif</dd></div>
            </dl>

            @if ($card['summary'])
                <p class="dev-summary" data-card-text>{{ $card['summary'] }}</p>
            @endif

            <h3 class="dev-sub">Залежності</h3>
            <div class="dev-two">
                <div>
                    <div class="dev-muted">Залежить від</div>
                    <ul class="dev-list">
                        @forelse ($card['dependsOn'] as $r)
                            <li>@if ($r['known'])<a class="dev-link" href="{{ $this->cardUrl($r['id']) }}">{{ $r['id'] }}</a> <span data-card-text>{{ $r['label'] }}</span> <span class="dev-muted">{{ $r['status'] }}</span>@else {{ $r['id'] }} <span class="dev-muted">картки немає</span>@endif</li>
                        @empty
                            <li class="dev-muted">нічого</li>
                        @endforelse
                    </ul>
                </div>
                <div>
                    <div class="dev-muted">Чекає на цю картку</div>
                    <ul class="dev-list">
                        @forelse ($card['blocks'] as $r)
                            <li><a class="dev-link" href="{{ $this->cardUrl($r['id']) }}">{{ $r['id'] }}</a> <span data-card-text>{{ $r['label'] }}</span> <span class="dev-muted">{{ $r['status'] }}</span></li>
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
                        <li>ADR {{ $n }}@if ($dec && $dec['title']): {{ $dec['title'] }}@endif @if ($dec && $dec['path'])@if ($url = RepoLinks::file($dec['path']))<a class="dev-link" href="{{ $url }}" target="_blank" rel="noopener"><code>{{ $dec['path'] }}</code></a>@else<code>{{ $dec['path'] }}</code>@endif @endif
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
                    <div class="dev-wide"><dt>Коміти з кодом</dt><dd>@foreach ($h['codeHashes'] as $hash)@if ($url = RepoLinks::commit($hash))<a class="dev-link" href="{{ $url }}" target="_blank" rel="noopener"><code>{{ $hash }}</code></a> @else<code>{{ $hash }}</code> @endif @endforeach</dd></div>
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
            @php $st = $this->standing; @endphp
            <section class="dev-standing">
                <h2 class="dev-title">Чекає на людину</h2>
                <p class="dev-muted">Єдиний розділ, що потребує дії. Картка готова до запуску, коли всі її залежності зі статусом done (або їх немає).</p>

                {{-- P-263: the cut is ProjectStanding::$reviewSplit (a browser-check section, then its closing line); nothing is sorted or counted here but the cards of one list. Every card stays on the page: the unchecked ones are neither hidden nor folded. --}}
                @php
                    $split = $st->reviewSplit;
                    $parts = [
                        ['key' => 'browser', 'title' => 'Перевірено в браузері — лишилось прочитати', 'subs' => [
                            ['key' => 'nothing', 'title' => 'Власникові не лишається нічого', 'cards' => $split['nothing']],
                            ['key' => 'remains', 'title' => 'Перевірено, але щось лишилось власникові', 'cards' => $split['remains']],
                            ['key' => 'unsummarised', 'title' => 'Розділ є, рядка підсумку немає', 'cards' => $split['unsummarised']],
                        ]],
                        ['key' => 'self', 'title' => 'Треба подивитись самому', 'subs' => [
                            ['key' => 'unchecked', 'title' => null, 'cards' => $split['unchecked']],
                        ]],
                    ];
                @endphp
                <h3 class="dev-sub">На погляд власника (review) <span class="dev-muted">{{ count($st->waitingReview) }}</span></h3>
                @foreach ($parts as $part)
                    @php $partTotal = array_sum(array_map(fn ($x) => count($x['cards']), $part['subs'])); @endphp
                    <h4 class="dev-sub" data-review-group="{{ $part['key'] }}">{{ $part['title'] }} <span class="dev-muted">{{ $partTotal }}</span></h4>
                    @foreach ($part['subs'] as $sub)
                        @if ($sub['title'] !== null)
                            <p class="dev-muted" data-review-sub="{{ $sub['key'] }}">{{ $sub['title'] }}: {{ count($sub['cards']) }}</p>
                        @endif
                        @if ($sub['cards'] !== [] || ($loop->last && $partTotal === 0))
                        <ul class="dev-list">
                            @forelse ($sub['cards'] as $c)
                                {{-- P-180: the label is a switch, the ID stays a link to the whole card. A native details/summary: it opens from the keyboard and tells assistive technology its state by itself, needs no script (the P-81 guard keeps Alpine state out of this view) and the text is already on the page, so showing it asks the server for nothing. --}}
                                <li class="dev-review-card" data-review-card="{{ $c['id'] }}">
                                    <div class="dev-review">
                                        <a class="dev-link" href="{{ $this->cardUrl($c['id']) }}">{{ $c['id'] }}</a>
                                        <details class="dev-review-details" data-review-details>
                                            <summary class="dev-toggle" data-review-toggle data-card-text>{{ $c['label'] }}</summary>
                                            <div class="dev-check dev-text" data-review-check data-card-text>
                                                @if (($c['ownerCheck'] ?? null) !== null && $c['ownerCheck'] !== '')
                                                    {{ $this->ownerCheckHtml($c['ownerCheck']) }}
                                                @else
                                                    <p class="dev-bad">У картці немає розділу «Перевірка власником».</p>
                                                @endif
                                            </div>
                                        </details>
                                    </div>
                                    {{-- P-263 (reopened): the summary is a block after the row, not a flex neighbour in it, so it starts a new line by construction and never shares a line with the ID. Its width is capped in development.css (.dev-review-remains). --}}
                                    @if ($sub['key'] === 'remains')
                                        <div class="dev-muted dev-review-remains" data-review-remains data-card-text>Лишається власникові: {{ $c['browser']['summary']['text'] }}</div>
                                    @endif
                                </li>
                            @empty
                                <li class="dev-muted">таких карток немає</li>
                            @endforelse
                        </ul>
                        @endif
                    @endforeach
                @endforeach

                <h3 class="dev-sub">Заблоковано залежністю (todo) <span class="dev-muted">{{ count($st->blocked) }}</span></h3>
                <ul class="dev-list">
                    @forelse ($st->blocked as $c)
                        <li><a class="dev-link" href="{{ $this->cardUrl($c['id']) }}">{{ $c['id'] }}</a> <span data-card-text>{{ $c['label'] }}</span>
                            <span class="dev-muted">· чекає на:</span>
                            @foreach ($c['openDependencies'] as $d)
                                @if ($d['known'])<a class="dev-link" href="{{ $this->cardUrl($d['id']) }}">{{ $d['id'] }}</a> <span class="dev-muted">({{ $d['status'] }})</span>@else{{ $d['id'] }} <span class="dev-muted">(картки немає)</span>@endif{{ $loop->last ? '' : ',' }}
                            @endforeach
                        </li>
                    @empty
                        <li class="dev-muted">таких карток немає</li>
                    @endforelse
                </ul>

                <h3 class="dev-sub">Готові до запуску (todo, залежності закриті) <span class="dev-muted">{{ count($st->ready) }}</span></h3>
                <ul class="dev-list">
                    @forelse ($st->ready as $c)
                        <li><a class="dev-link" href="{{ $this->cardUrl($c['id']) }}">{{ $c['id'] }}</a> <span data-card-text>{{ $c['label'] }}</span></li>
                    @empty
                        <li class="dev-muted">таких карток немає</li>
                    @endforelse
                </ul>
            </section>

            {{-- P-231: the grouping is OwnerCheckList::group(), the same call that writes OWNER-CHECKS.md; nothing is grouped or counted here but the cards of one group. A group keyed by a screen address links to it; the others show their name only. --}}
            @php $checks = $this->ownerChecks; @endphp
            <section class="dev-standing-owner-checks">
                <h2 class="dev-title">Перевірки власника за місцем</h2>
                <p class="dev-muted">Ті самі картки в review, згруповані за місцем, як у <code>docs/tasks/OWNER-CHECKS.md</code>. Картка, що називає два екрани, стоїть в обох. «Де» і «Що» взято з картки дослівно.</p>
                @forelse ($checks['groups'] as $g)
                    @php $screen = $this->ownerCheckUrl($g['key']); @endphp
                    <h3 class="dev-sub" data-owner-group="{{ $g['key'] }}">{{ $g['key'] }} <span class="dev-muted">{{ count($g['cards']) }}</span>@if ($screen) <a class="dev-link" href="{{ $screen }}" target="_blank" rel="noopener" data-owner-screen>відкрити екран</a>@endif</h3>
                    <ul class="dev-list">
                        @foreach ($g['cards'] as $c)
                            <li data-owner-card="{{ $c->id }}">
                                <div class="dev-review">
                                    <a class="dev-link" href="{{ $this->cardUrl($c->id) }}">{{ $c->id }}</a>
                                    @if ($screen)<a class="dev-link" href="{{ $screen }}" target="_blank" rel="noopener">{{ $g['key'] }}</a>@endif
                                    <details class="dev-review-details">
                                        <summary class="dev-toggle" data-card-text>{{ $c->label() !== '' ? $c->label() : $c->id }}</summary>
                                        <div class="dev-check dev-text" data-card-text>
                                            {{ $this->ownerCheckWhere($c) }}
                                            {{ $this->ownerCheckWhat($c) }}
                                        </div>
                                    </details>
                                </div>
                            </li>
                        @endforeach
                    </ul>
                @empty
                    <p class="dev-muted">Карток у review немає, перевіряти нічого.</p>
                @endforelse
            </section>

            {{-- P-399: the test files as they lie on disk, read by TestCorpus on every request; nothing is run and nothing is cached. Every group is a native details, closed, with its count in the summary (the mechanism of P-180 above). The browser tests are a section of their own: no ordinary run includes them. --}}
            @php $tests = $this->tests; @endphp
            <section class="dev-standing-tests" data-tests>
                <h2 class="dev-title">Тести</h2>
                @if ($tests->missing)
                    <div class="dev-notice dev-notice-warn">Каталог <code>tests</code> не знайдено ({{ $tests->dir }}): екран не має звідки прочитати тести.</div>
                @else
                    @php $ordinary = $tests->methodCount('Unit') + $tests->methodCount('Feature'); @endphp
                    <p class="dev-muted" data-tests-numbers>
                        У файлах написано <strong>{{ $tests->methodCount() }}</strong> методів-тестів у {{ $tests->fileCount() }} файлах; з них у звичайному прогоні (<code>artisan test</code>: Unit і Feature) — {{ $ordinary }}, браузерних — {{ $tests->methodCount(TestCorpus::BROWSER) }}.
                        Назви методів у розмітку не їдуть: файл показує їх, коли його відкрити (P-531).
                        Це не число тестів, які покаже прогін: він рахує <strong>випадки</strong>, а метод із провайдером даних дає їх кілька, і таких методів у файлах {{ $tests->providerCount() }}. Скільки випадків вони дають, з файлів не видно: це знає лише <code>artisan test --list-tests</code>, а екран нічого не запускає. Тверджень (assert) у цьому переліку немає з тієї ж причини.
                    </p>
                    @foreach (TestCorpus::SUITES as $suite)
                        @php $isBrowser = $suite === TestCorpus::BROWSER; @endphp
                        <details class="dev-details{{ $isBrowser ? ' dev-details-browser' : '' }}" data-test-suite="{{ $suite }}">
                            <summary class="dev-toggle">{{ $suite }} <span class="dev-muted">{{ $tests->methodCount($suite) }} методів у {{ $tests->fileCount($suite) }} файлах@if ($tests->providerCount($suite)), з них із провайдером даних: {{ $tests->providerCount($suite) }}@endif</span>@if ($isBrowser) <span class="dev-road-marker" data-test-browser-mark>браузерні</span>@endif</summary>
                            @if ($isBrowser)
                                <p class="dev-muted" data-test-browser-note>У звичайний прогін <code>artisan test</code> ці тести не входять: <code>phpunit.xml</code> їх не називає. Їх ганяє <code>tools/browser.sh</code> (<code>phpunit.dusk.xml</code>), окремим прогоном у справжньому Chrome.</p>
                            @endif
                            @forelse ($tests->catalogues($suite) as $dirName => $dirFiles)
                                <details class="dev-details dev-details-nested" data-test-group="{{ $suite }}/{{ $dirName }}">
                                    <summary class="dev-toggle">{{ $dirName === '' ? '(без каталогу, прямо в '.$suite.')' : $dirName }} <span class="dev-muted">{{ TestCorpus::methodsIn($dirFiles) }} методів у {{ count($dirFiles) }} файлах</span></summary>
                                    <ul class="dev-list">
                                        @foreach ($dirFiles as $f)
                                            @php $open = in_array($f['path'], $this->openTestFiles, true); @endphp
                                            <li data-test-file="{{ $f['path'] }}">
                                                <details class="dev-details dev-details-nested" @if ($open) open @endif>
                                                    {{-- P-531: the names of the methods are not in the markup until this file is opened; the count is always here. --}}
                                                    <summary class="dev-toggle" wire:click="toggleTestFile('{{ $f['path'] }}')"><code>{{ basename($f['path']) }}</code> <span class="dev-muted">{{ count($f['methods']) }}</span></summary>
                                                    @if ($open)<ul class="dev-list">@foreach ($f['methods'] as $m)<li data-test-method>{{ $m['name'] }}{{ $m['provider'] ? ' (провайдер даних: випадків більше)' : '' }}</li>@endforeach</ul>@endif
                                                </details>
                                            </li>
                                        @endforeach
                                    </ul>
                                </details>
                            @empty
                                <p class="dev-muted">Файлів немає.</p>
                            @endforelse
                        </details>
                    @endforeach
                @endif
            </section>

            {{-- P-215: read from the Дорожня карта section of MILESTONES.md and nowhere else. No number is drawn from the steps and no state from the cards (ADR 0030). --}}
            <section class="dev-standing-roadmap">
                <h2 class="dev-title">Дорожня карта</h2>
                <p class="dev-muted">Кроки в порядку файлу <code>docs/tasks/MILESTONES.md</code>; стан кожного й позначку поточного кроку ставить людина, екран їх лише читає. Кроки не рівні між собою, тож підсумку по них немає.</p>
                @if ($st->roadmap === [])
                    <div class="dev-notice dev-notice-warn">{{ $st->roadmapProblem }}</div>
                @else
                    @if ($st->roadmapProblem !== null)
                        <div class="dev-notice dev-notice-warn">{{ $st->roadmapProblem }}</div>
                    @endif
                    <ol class="dev-roadmap">
                        @foreach ($st->roadmap as $r)
                            <li class="dev-road-step{{ $r['here'] ? ' dev-road-here' : '' }}" data-road-step @if ($r['here']) data-road-here aria-current="step" @endif>
                                <div class="dev-road-head">{{ $r['step'] }} <span class="dev-road-state">{{ $r['state'] }}</span>@if ($r['here']) <span class="dev-road-marker">ми тут</span>@endif</div>
                                <div class="dev-road-line"><span>Що в ньому:</span> {{ $r['contents'] }}</div>
                                <div class="dev-road-line"><span>Коли закривається:</span> {{ $r['closes'] }}</div>
                            </li>
                        @endforeach
                    </ol>
                @endif
            </section>

            {{-- P-233: the subsection "Де ми насправді" of the roadmap section, read from the same file; nothing of its text is kept here. --}}
            <section class="dev-standing-where">
                <h2 class="dev-title">Де ми насправді</h2>
                @if ($st->whereWeAreProblem !== null)
                    <div class="dev-notice dev-notice-warn">{{ $st->whereWeAreProblem }}</div>
                @else
                    @foreach ($st->whereWeAre as $b)
                        @if ($b['type'] === 'p')
                            <p class="dev-where-text">{!! \App\Support\Docs\ProjectStanding::emphasis($b['text']) !!}</p>
                        @else
                            <table class="adm-rows dev-table dev-where-table">
                                <thead><tr>@foreach ($b['rows'][0] as $i => $cell)<th>@if ($i === 0 && $cell === '')Показник@else{!! \App\Support\Docs\ProjectStanding::emphasis($cell) !!}@endif</th>@endforeach</tr></thead>
                                <tbody>
                                    @foreach (array_slice($b['rows'], 1) as $row)
                                        <tr>@foreach ($row as $cell)<td>{!! \App\Support\Docs\ProjectStanding::emphasis($cell) !!}</td>@endforeach</tr>
                                    @endforeach
                                </tbody>
                            </table>
                        @endif
                    @endforeach
                @endif
            </section>

            <section class="dev-standing-modules">
                <h2 class="dev-title">Модулі: оголошений стан</h2>
                <p class="dev-muted">Стан ставить людина в <code>docs/tasks/MILESTONES.md</code>; екран його лише читає й нічого не виводить із карток. Число карток нижче — <strong>із написаного</strong>, а не з потрібного: нуль карток означає, що про модуль ще не думали подробицями, а не що робити нічого.</p>
                @if ($st->modulesProblem !== null)
                    <div class="dev-notice dev-notice-warn">{{ $st->modulesProblem }}</div>
                @else
                    <table class="adm-rows dev-table">
                        <thead><tr><th>№</th><th>Модуль</th><th>Стан (оголошений)</th><th>Віха</th><th>Закрито карток (із написаного)</th></tr></thead>
                        <tbody>
                            @foreach ($st->modules as $m)
                                <tr>
                                    <td>{{ $m['number'] }}</td>
                                    <td>{{ $m['name'] }}</td>
                                    <td>{{ $m['state'] }}</td>
                                    <td>@if ($m['milestone'] === null)<span class="dev-bad">віхи немає</span>@else{{ $m['milestone'] }}@endif</td>
                                    <td>
                                        @if ($m['milestone'] === null)
                                            <span class="dev-muted">віхи немає, тож картки цього модуля ніде не порахуються</span>
                                        @elseif ($m['cards'] === 0)
                                            <span class="dev-bad">карток немає</span> <span class="dev-muted">у віхи нічого не написано, закривати нічого</span>
                                        @elseif ($m['sharedWith'] !== [])
                                            {{ $m['done'] }} із написаного: {{ $m['cards'] }}
                                            <div class="dev-muted">віха спільна з: {{ implode(', ', $m['sharedWith']) }}; картка має віху, а не модуль, тож окремо не порахувати</div>
                                        @else
                                            {{ $m['done'] }} із написаного: {{ $m['cards'] }}
                                        @endif
                                        @if ($m['cancelled'])<div class="dev-muted">скасовано, не враховано: {{ $m['cancelled'] }}</div>@endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                    @foreach ($st->unplaced as $u)
                        <p class="dev-muted">Поза переліком модулів (віха «{{ $u['milestone'] === '' ? 'порожня' : $u['milestone'] }}»): {{ implode(', ', $u['ids']) }}.</p>
                    @endforeach
                @endif
            </section>

            <section class="dev-standing-returns">
                <h2 class="dev-title">Повернення до прийнятої роботи</h2>
                <div class="dev-where-text">
                    <h3 class="dev-sub">Скільки разів ми поверталися до вже прийнятого</h3>
                    <p>Коли картка виду «доведення» або «дефект» посилається в «Залежності» на іншу картку — ми повернулися до роботи, яку вже приймали: або довести те, що лишилося без сторожа, або полагодити те, що зламалося. Наприклад, <code>P-205</code> («сума не відʼємна») повернулася до <code>P-199</code> і <code>P-204</code>, а з приймання самої <code>P-205</code> вийшла <code>P-211</code>.</p>
                    <p>Це число відповідає не на питання «скільки зроблено», а на питання «як іде робота». Там, де повернень багато, робота крутиться на місці — і це варто бачити поруч із будь-яким числом про зроблене.</p>
                    <p>Порівнюємо з картками тієї самої віхи, які <strong>щось будували</strong>: без виду «процес» (він обслуговує решту) і без скасованих (вони не робота).</p>
                    <p class="dev-muted">Як відібрано: картка виду доведення або дефект (не скасована), що в «Залежності» називає іншу картку. Правило те саме, що у звіті <code>docs:tasks:report</code>. Рядок — за віхою повертальної картки.</p>
                </div>
                <table class="adm-rows dev-table">
                    <thead><tr><th>Віха</th><th>Модулі</th><th>Повернень</th><th>Які</th></tr></thead>
                    <tbody>
                        @foreach ($st->returns as $r)
                            <tr>
                                <td>{{ $r['milestone'] === '' ? 'порожня' : $r['milestone'] }}</td>
                                <td>{{ implode(', ', $r['modules']) }}</td>
                                <td>{{ $r['count'] }} <span class="dev-muted">з {{ $r['of'] }} карток цієї віхи, що щось будували</span></td>
                                <td>@foreach ($r['cards'] as $c)<a class="dev-link" href="{{ $this->cardUrl($c['id']) }}">{{ $c['id'] }}</a> @endforeach</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>

            </section>

            {{-- P-501: the one block on this screen whose numbers are TYPED, and the reason is in SuiteOptimisation's
                 docblock: they are measurements of runs that happened once, on a named day, against a tree that has
                 moved. Each carries that date and the card that holds its proof. Nothing here is read live. --}}
            <section class="dev-standing-suite" data-suite-optimisation>
                <h2 class="dev-title">Ціна повної збірки: що з нею робили</h2>
                <p class="dev-muted">
                    Кожен пуш проходить через усю збірку, і платимо за неї стільки разів, скільки пушимо. Усе нижче зміряно
                    <strong>{{ \App\Support\Project\SuiteOptimisation::MEASURED }}</strong>, і це <em>заміри</em>, а не
                    живі показники: прогін, що був одного дня, перечитати не можна. Тому кожне число тут названо разом
                    із карткою, яка несе його доказ. Що збірка коштує <em>сьогодні</em> — каже розділ «Тести» і журнал
                    прогонів, а не цей блок.
                </p>

                <p class="dev-muted" data-suite-total>
                    Разом: <strong>{{ \App\Support\Project\SuiteOptimisation::before() }} с</strong> &rarr;
                    <strong>{{ \App\Support\Project\SuiteOptimisation::after() }} с</strong>,
                    тобто на {{ \App\Support\Project\SuiteOptimisation::saved() }} секунд коротше.
                </p>

                <h3 class="dev-title dev-title-sub">З чого починали</h3>
                <p class="dev-muted" data-suite-origin>
                    Найраніший прогін, що лишив по собі рядок у журналі —
                    <strong>{{ \App\Support\Project\SuiteOptimisation::ORIGIN_DATE }}</strong>:
                    {{ \App\Support\Project\SuiteOptimisation::ORIGIN_TESTS }} тестів за
                    {{ \App\Support\Project\SuiteOptimisation::ORIGIN_SECONDS }} с. Сьогодні тестів
                    {{ \App\Support\Project\SuiteOptimisation::TESTS_NOW }} — майже вдвічі більше — за
                    {{ \App\Support\Project\SuiteOptimisation::after() }} с. Що було до того рядка, ніхто не міряв,
                    і цей блок цього не вигадує.
                </p>
                <ul class="dev-list" data-suite-earlier>
                    @foreach (\App\Support\Project\SuiteOptimisation::earlier() as $step)
                        <li data-suite-earlier-card="{{ $step['card'] }}"><strong>{{ $step['title'] }}.</strong> {{ $step['text'] }} <span class="dev-muted">({{ $step['card'] }})</span></li>
                    @endforeach
                </ul>

                <h3 class="dev-title dev-title-sub">Чотири щаблі одного дня</h3>
                <ol class="dev-list">
                    @foreach (\App\Support\Project\SuiteOptimisation::stages() as $stage)
                        <li data-suite-stage="{{ $stage['card'] }}">
                            <details class="dev-details">
                                <summary class="dev-toggle">
                                    {{ $stage['title'] }}
                                    <span class="dev-muted">{{ $stage['before'] }} с &rarr; {{ $stage['after'] }} с · {{ $stage['card'] }}</span>
                                </summary>
                                <p class="dev-muted"><strong>Що було не так.</strong> {{ $stage['problem'] }}</p>
                                <p class="dev-muted"><strong>Що зробили.</strong> {{ $stage['done'] }}</p>
                                <p class="dev-muted"><strong>Чим доведено.</strong> {{ $stage['proof'] }}</p>
                            </details>
                        </li>
                    @endforeach
                </ol>

                <h3 class="dev-title dev-title-sub">Знайдене дорогою, і воно важить більше за секунди</h3>
                <p class="dev-muted">
                    Робота йшла по секунди. Найцінніше з неї — те, на що наткнулись, шукаючи інше: жодна з цих вад не
                    червонила збірку, і жодну не видно з самого коду.
                </p>
                <ul class="dev-list" data-suite-aside>
                    @foreach (\App\Support\Project\SuiteOptimisation::byTheWay() as $aside)
                        <li data-suite-aside-card="{{ $aside['card'] }}">{{ $aside['text'] }} <span class="dev-muted">({{ $aside['card'] }})</span></li>
                    @endforeach
                </ul>
            </section>

            {{-- P-586: the dynamics of the days, drawn from the numbers the daily reports froze (DailyNumbers over
                 the committed .md, never git). Plain SVG and no script: the page carries no Alpine expression by rule
                 (P-81) and no Tailwind, a canvas cannot be read by a keyboard or a screen reader without a table
                 beside it anyway - and the same table is what lets anyone check the drawing against the text below.
                 A DAY WITH NO NUMBER BREAKS THE LINE instead of touching the floor: «—» in a report is an empty list
                 (a measured zero), a missing line is silence, and the two must not look alike. --}}
            @php $chart = $this->dailyChart(); @endphp
            @if ($chart !== null)
                <section class="dev-standing-suite" data-daily-chart>
                    <h2 class="dev-title">Динаміка по днях</h2>
                    <p class="dev-muted">
                        Числа — з денних звітів ({{ count($chart['days']) }} днів), тих самих, що нижче текстом: екран їх
                        лише читає й нічого не перераховує. Пік закритих — {{ $chart['peak']['closed']['closed'] }}
                        ({{ $chart['peak']['closed']['title'] }}), пік комітів з кодом — {{ $chart['peak']['code']['code'] }}
                        ({{ $chart['peak']['code']['title'] }}).
                    </p>
                    <svg class="dev-chart" viewBox="0 0 960 220" role="img" aria-labelledby="dev-chart-title dev-chart-desc" data-chart-svg>
                        <title id="dev-chart-title">Динаміка по днях: закриті картки, написані картки, коміти з кодом</title>
                        <desc id="dev-chart-desc">Найбільше за день: закрито {{ $chart['peak']['closed']['closed'] }} ({{ $chart['peak']['closed']['title'] }}), написано {{ $chart['peak']['written']['written'] }} ({{ $chart['peak']['written']['title'] }}), комітів з кодом {{ $chart['peak']['code']['code'] }} ({{ $chart['peak']['code']['title'] }}). Ті самі числа таблицею — під діаграмою.</desc>
                        @foreach ($chart['grid'] as $line)
                            <line class="dev-chart-grid" x1="44" x2="952" y1="{{ $line['y'] }}" y2="{{ $line['y'] }}" />
                            <text class="dev-chart-label" x="38" y="{{ $line['y'] + 4 }}" text-anchor="end">{{ $line['label'] }}</text>
                        @endforeach
                        @foreach ($chart['ticks'] as $tick)
                            <text class="dev-chart-label" x="{{ $tick['x'] }}" y="214" text-anchor="middle">{{ $tick['label'] }}</text>
                        @endforeach
                        <polyline class="dev-chart-line dev-chart-code" points="{{ $chart['lines']['code'] }}" />
                        <polyline class="dev-chart-line dev-chart-written" points="{{ $chart['lines']['written'] }}" />
                        <polyline class="dev-chart-line dev-chart-closed" points="{{ $chart['lines']['closed'] }}" />
                    </svg>
                    <ul class="dev-chart-legend" data-chart-legend>
                        <li><span class="dev-chart-key dev-chart-key-closed"></span>картки закриті</li>
                        <li><span class="dev-chart-key dev-chart-key-written"></span>картки написані</li>
                        <li><span class="dev-chart-key dev-chart-key-code"></span>коміти з кодом</li>
                    </ul>
                    <details class="dev-chart-table" data-chart-table>
                        <summary class="dev-toggle">Ті самі числа таблицею</summary>
                        <table class="adm-rows dev-table">
                            <thead><tr><th>День</th><th>Закриті</th><th>Написані</th><th>Коміти з кодом</th><th>Коміти всього</th></tr></thead>
                            <tbody>
                                @foreach (array_reverse($chart['days']) as $day)
                                    <tr data-chart-day="{{ $day['date'] }}">
                                        <td>{{ $day['title'] }}</td>
                                        <td class="dev-num">{{ $day['closed'] ?? '' }}</td>
                                        <td class="dev-num">{{ $day['written'] ?? '' }}</td>
                                        <td class="dev-num">{{ $day['code'] ?? '' }}</td>
                                        <td class="dev-num">{{ $day['commits'] ?? '' }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </details>
                </section>
            @endif

            {{-- P-510: the daily reports. The screen READS them and recomputes nothing (ADR 0030 §1): the
                 numbers in a report describe THAT day, are frozen in its file, and the date is their
                 signature (§3).
                 P-585: every day opens where it stands, not only the newest - the same native details/summary
                 the review cards use (:194, P-180): no script, it opens from the keyboard and says its own
                 state to assistive technology. The whole list folds the same way, and every day starts CLOSED
                 (owner, 01.11): the screen opens as a list of dates, and text appears where it is asked for.
                 The text of a report is excluded from the page's contents (data-daily-text): a report's own
                 «Зміряно» is a heading of THAT day, not a section of this page - 42 reports would otherwise
                 put 84 strays into the contents. --}}
            <section class="dev-standing-suite" data-daily-reports>
                <h2 class="dev-title">Денні звіти</h2>
                @php $reports = $this->dailyReports(); @endphp
                @if ($reports === [])
                    <p class="dev-muted">Звітів ще немає: їх створює <code>docs:day --backfill</code>.</p>
                @else
                    <p class="dev-muted">
                        Усього днів: <strong data-daily-count>{{ count($reports) }}</strong>. Числа кожного звіту
                        зміряні <em>того</em> дня і більше не перераховуються — їхній підпис і є дата дня.
                        Кожен день розкривається на місці; за замовчуванням усі закриті.
                    </p>
                    <details class="dev-daily-all" data-daily-all open>
                        <summary class="dev-toggle" data-daily-all-toggle>Перелік днів <span class="dev-muted">{{ count($reports) }}</span></summary>
                        <ul class="dev-list" data-daily-list>
                            @foreach ($reports as $report)
                                @php $isLatest = $loop->first; @endphp
                                <li data-daily-day="{{ $report['date'] }}">
                                    {{-- Closed by default, every one of them (owner, 01.11): the screen opens as a LIST of days,
                                         and a day is read because someone asked for it. The newest is no exception - it is the
                                         first line, which is where the eye goes anyway. --}}
                                    <details class="dev-daily-day" data-daily-details>
                                        {{-- A ternary, not an inline @if: Blade does not see a directive whose @ follows a letter
                                             (`...-date@endif`), so the @if would never close - and the attribute has to end right
                                             at the `>` for the guard that reads `data-daily-latest-date>`. --}}
                                        <summary class="dev-toggle" {{ $isLatest ? 'data-daily-latest-date' : '' }}>{{ $report['title'] }}</summary>
                                        <div class="dev-text dev-daily-text" data-daily-text {{ $isLatest ? 'data-daily-latest' : '' }}>{!! $this->dailyReportHtml($report) !!}</div>
                                    </details>
                                </li>
                            @endforeach
                        </ul>
                    </details>
                @endif
            </section>

            <h2 class="dev-title">Усі картки</h2>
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

            {{-- P-181: the heading is a button, not an Alpine or details state: the open set lives in the address, so the server draws it. A folded section keeps its heading and its count. --}}
            @foreach ($groups as $milestone => $cards)
                @php $isOpen = $this->sectionIsOpen($milestone); @endphp
                {{-- P-585: a milestone is a SUBheading of «Усі картки», so the contents nest it there instead of
                     standing it beside the section it belongs to. The classes and the fold of P-181 are untouched:
                     only the level of the heading changed. --}}
                <h3 class="dev-title dev-title-sub dev-section-title" data-section="{{ D::sectionKey($milestone) }}">
                    <button type="button" class="dev-fold" wire:click="toggleSection('{{ D::sectionKey($milestone) }}')" aria-expanded="{{ $isOpen ? 'true' : 'false' }}" data-section-toggle @disabled($this->filtering())>{{ $milestone === '' ? 'без віхи' : $milestone }} <span class="dev-muted">{{ count($cards) }}</span></button>
                </h3>
                @if ($isOpen)
                <table class="adm-rows dev-table" data-section-rows="{{ D::sectionKey($milestone) }}">
                    <thead><tr><th>Картка</th><th>Ярлик</th><th>Вид</th><th>Статус</th><th>Виконавець</th><th>Закрито</th><th>Тривалість <span class="dev-muted">(самозвіт)</span></th><th>Тести <span class="dev-muted">(зміряно)</span></th></tr></thead>
                    <tbody>
                        @foreach ($cards as $c)
                            <tr>
                                <td class="dev-id"><a class="dev-link" href="{{ $this->cardUrl($c['id']) }}">{{ $c['id'] }}</a></td>
                                <td>@if ($c['label'] === '')<span class="dev-bad">ярлика не розібрано</span>@else<span data-card-text>{{ $c['label'] }}</span>@endif
                                    @if ($c['summary'])<div class="dev-muted" data-card-text>{{ $c['summary'] }}</div>@endif</td>
                                <td>{{ $c['kind'] }}</td>
                                <td>{{ $c['status'] }}</td>
                                <td>{{ $c['executor'] }}</td>
                                <td>{{ $fmt($c['history']['closed'] ?? null) }}</td>
                                @php $w = $c['history']['work'] ?? null; @endphp
                                <td data-card-duration="{{ $c['id'] }}">{{ D::duration($w['seconds'] ?? null) }}@if (($w['seconds'] ?? null) !== null && $w['missing'] > 0) <span class="dev-muted">не всі прогони</span>@endif</td>
                                {{-- P-495: not the executor's word about himself but what the runs cost, from the run log. A card
                                     no run NAMED is empty, never nought: the prefix that joins them is a convention, and a run
                                     that named no card belongs to nobody rather than to its neighbour. --}}
                                @php $tst = $c['history']['tested'] ?? null; @endphp
                                <td data-card-tested="{{ $c['id'] }}">@if ($tst === null)@else{{ D::duration($tst['seconds']) }} <span class="dev-muted">за {{ $tst['runs'] }}</span>@endif</td>
                            </tr>
                        @endforeach
                    </tbody>
                    @php $sd = D::sectionDuration($cards); @endphp
                    <tfoot>
                        <tr data-section-duration="{{ D::sectionKey($milestone) }}">
                            <td colspan="6">Разом за розділ <span class="dev-muted">(самозвіт виконавців з трейлерів комітів, не вимір і не вік картки; де трейлера немає, часу в сумі немає)</span></td>
                            <td>{{ $sd['covered'] === 0 ? 'немає даних' : D::duration($sd['seconds']) }} · по {{ $sd['covered'] }} із {{ $sd['total'] }} карток розділу</td>
                        </tr>
                    </tfoot>
                </table>
                @endif
            @endforeach
        @endif
    @endif
</x-filament-panels::page>
