{{--
    The card of this page (see the page class). An EXPLANATION, not a how-to: nothing here tells anyone to press anything.

    The rule of this file: NO DIGIT is typed in it. Every number, version, time and name that can drift comes from
    App\Support\Project\Blueprint through the page class, and is printed with its source beside it. The prose is
    written once; the facts are read each time the page opens. Ordinals ("level N", "boundary N") come from loops.
    Colours are the theme's own variables (resources/css/filament/how-it-is-built.css, `adm-arch-*`); no Tailwind
    utilities (the panel loads none), no comments inside HTML attributes, no script.
--}}
<x-filament-panels::page data-toc>
    <div class="adm-arch" data-how-built>

        <div class="adm-arch-notice" data-how-built-notice>
            <p><strong>{{ __('Як читати.') }}</strong> {!! __('Це пояснення, не інструкція: воно відповідає на «чому так влаштовано», а «як зробити» живе на сторінці :how, довідкові факти — на дошці :board.', ['how' => '<a href="'.e(\App\Modules\Rental\Filament\Pages\HowRentalWorks::getUrl()).'">'.e(__('Як працює прокат')).'</a>', 'board' => '<a href="'.e(\App\Filament\Pages\Development::getUrl()).'">'.e(__('Розробка')).'</a>']) !!}</p>
            <p>{{ __('Проза написана раз і може відставати.') }} <strong>{{ __('Числа, версії й назви читаються під час відкриття сторінки') }}</strong>{{ __(', і біля кожного стоїть, звідки його прочитано. Розійшлися проза й число — вірте числу й виправте прозу.') }}</p>
        </div>

        {{-- ===== level: overview ===== --}}
        <section class="adm-arch-section" id="overview" data-level="overview">
            <h2 class="adm-arch-h2"><span class="adm-arch-level">{{ __('Рівень :n', ['n' => $this->levelNumber('overview')]) }}</span> {{ __('Загальний вигляд: шари стопкою') }}</h2>
            <p class="adm-arch-lead">{{ __('Одна діаграма не може показати все, тому їх кілька, від грубої до докладної. Це найгрубіша: кожен шар одним абзацом, і те, що в ньому можна виміряти. Згори вниз — від людей до приладів, що стежать за всім іншим.') }}</p>

            <ol class="adm-arch-stack">
                @foreach ($this->layers() as $layer)
                    <li class="adm-arch-layer" id="layer-{{ $layer['key'] }}" data-layer="{{ $layer['key'] }}">
                        <div class="adm-arch-layer-head">
                            <span class="adm-arch-layer-no">{{ $loop->iteration }}</span>
                            <h3 class="adm-arch-h3">{{ $layer['title'] }}</h3>
                        </div>
                        <p>{{ $layer['text'] }}</p>
                        @include('filament.pages.how-it-is-built.facts', ['facts' => $layer['facts']])
                        @if ($layer['where'])
                            <p class="adm-arch-more"><a href="#{{ $layer['where'] }}">{{ __('Докладніше нижче') }}</a></p>
                        @endif
                    </li>
                @endforeach
            </ol>
        </section>

        {{-- ===== level: containers ===== --}}
        <section class="adm-arch-section" id="containers" data-level="containers">
            <h2 class="adm-arch-h2"><span class="adm-arch-level">{{ __('Рівень :n', ['n' => $this->levelNumber('containers')]) }}</span> {{ __('Контейнери: що запускається і з ким говорить') }}</h2>
            <p class="adm-arch-lead">{{ __('Контейнер тут — будь-що окремо запускане, не лише Docker-образ. Рамка — спільний проєкт; поза рамкою те, що проєктом не керується. Чого не видно на цьому рівні, свідомо винесено вбік: нутро застосунку — окремим блоком нижче.') }}</p>

            <div class="adm-arch-frame" data-frame>
                <div class="adm-arch-frame-title">{{ __('Docker-проєкт, служби з файла compose.yaml') }}</div>
                <div class="adm-arch-services">
                    @foreach ($this->services() as $service)
                        <div class="adm-arch-service {{ $service['profiles'] === [] ? 'adm-arch-service-always' : 'adm-arch-service-ondemand' }}" data-service="{{ $service['name'] }}">
                            <div class="adm-arch-service-name"><code>{{ $service['name'] }}</code></div>
                            <div class="adm-arch-service-mode">
                                @if ($service['profiles'] === [])
{{ __('живе постійно') }}
@else
                                    {{ __('лише на вимогу, профіль :profiles', ['profiles' => implode(', ', $service['profiles'])]) }}
                                @endif
                            </div>
                            <p class="adm-arch-service-role" data-service-role="{{ $service['role'] === null ? 'missing' : 'present' }}">
                                {{ $service['role'] ?? __('Опису немає: служба зʼявилась у compose.yaml, а про неї тут ще не написано.') }}
                            </p>
                        </div>
                    @endforeach
                </div>
            </div>

            <h3 class="adm-arch-h3">{{ __('Хто з ким говорить') }}</h3>
            <ul class="adm-arch-edges" data-edges>
                @foreach ($this->edges() as $edge)
                    <li class="adm-arch-edge" data-edge-from="{{ $edge['from'] }}" data-edge-to="{{ $edge['to'] }}">
                        <span class="adm-arch-node">{{ isset(\App\Filament\Pages\HowItIsBuilt::OUTSIDE[$edge['from']]) ? __(\App\Filament\Pages\HowItIsBuilt::OUTSIDE[$edge['from']]) : $edge['from'] }}</span>
                        @include('filament.pages.how-it-is-built.arrow', ['kind' => $edge['kind'], 'title' => __(\App\Filament\Pages\HowItIsBuilt::ARROW_KINDS[$edge['kind']])])
                        <span class="adm-arch-node">{{ isset(\App\Filament\Pages\HowItIsBuilt::OUTSIDE[$edge['to']]) ? __(\App\Filament\Pages\HowItIsBuilt::OUTSIDE[$edge['to']]) : $edge['to'] }}</span>
                        <span class="adm-arch-edge-label">{{ $edge['label'] }}</span>
                    </li>
                @endforeach
            </ul>

            <div class="adm-arch-legend" data-legend="containers">
                <strong>{{ __('Легенда.') }}</strong>
                @foreach (\App\Filament\Pages\HowItIsBuilt::ARROW_KINDS as $kind => $meaning)
                    <span class="adm-arch-legend-item">
                        @include('filament.pages.how-it-is-built.arrow', ['kind' => $kind, 'title' => __($meaning)])
                        {{ __($meaning) }}
                    </span>
                @endforeach
                <span class="adm-arch-legend-item"><span class="adm-arch-swatch"></span> {{ __('служба, що живе постійно') }}</span>
                <span class="adm-arch-legend-item"><span class="adm-arch-swatch adm-arch-swatch-ondemand"></span> {{ __('служба лише на вимогу') }}</span>
            </div>

            {{-- data --}}
            <h3 class="adm-arch-h3" id="data">{{ __('Дані: бази застосунку й легасі лише на читання') }}</h3>
            @php($notes = $this->dataNotes())
            <p>{{ __('Робоча база й тестова — різні бази, а в обгортці прогонів ще й різні екземпляри, тож тест не торкається робочих даних. Легасі — бази старого сайту, з яких переносять каталог і замовлення; до них застосунок підʼєднаний лише для читання.') }}</p>
            <table class="adm-arch-table" data-legacy-connections>
                <thead><tr><th>{{ __('підключення') }}</th><th>{{ __('база') }}</th><th>{{ __('користувач') }}</th></tr></thead>
                <tbody>
                    @foreach ($notes['legacy'] as $c)
                        <tr><td><code>{{ $c['name'] }}</code></td><td><code>{{ $c['database'] }}</code></td><td><code>{{ $c['username'] }}</code></td></tr>
                    @endforeach
                </tbody>
            </table>
            <p data-redis-sentence>{{ $notes['redis_sentence'] }}  {!! __('Налаштовано зараз: черга — :queue, сесії — :session, кеш — :cache.', ['queue' => '<code>'.e($notes['drivers']['queue']).'</code>', 'session' => '<code>'.e($notes['drivers']['session']).'</code>', 'cache' => '<code>'.e($notes['drivers']['cache']).'</code>']) !!}</p>

            {{-- application --}}
            <h3 class="adm-arch-h3" id="application">{{ __('Застосунок: одне ядро, модулі, вітрина окремо від адмінки') }}</h3>
            <p>{{ __('Один Laravel. Бізнес розкладений по модулях, і кожен тримає свою частину разом із її екранами адмінки; спільне — лише те, що не належить жодному. Вітрина й адмінка стоять на різних основах навмисно: покупцеві віддається проста розмітка, а адмінці — готова панель.') }}</p>
            <ul class="adm-arch-chips" data-modules>
                @foreach ($this->blueprintModules() as $module)
                    <li class="adm-arch-chip">{{ $module }}</li>
                @endforeach
            </ul>
            <p class="adm-arch-note">{!! __('Склад модулів прочитано з каталогу :dir. Версії й кількості екранів — у шарі «Застосунок» вище.', ['dir' => '<code>app/Modules</code>']) !!}</p>

            {{-- outside --}}
            <h3 class="adm-arch-h3" id="outside">{{ __('Зовнішні звʼязки: де система виходить назовні') }}</h3>
            <p>{{ __('Кожне місце коду, що саме звертається до мережі, знайдено пошуком; те, чого цей перелік не знає, зупиняє збірку, тож новий вихід назовні не з’явиться непоміченим.') }}</p>
            <table class="adm-arch-table" data-outbound>
                <thead><tr><th>{{ __('де в коді') }}</th><th>{{ __('навіщо') }}</th></tr></thead>
                <tbody>
                    @foreach ($this->outbound() as $caller)
                        <tr data-outbound-known="{{ $caller['known'] ? 'yes' : 'no' }}">
                            <td><code>{{ $caller['path'] }}</code></td>
                            <td>{{ $caller['role'] ?? __('Місце знайдено, а що воно робить, ще не описано.') }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
            <p data-schedule>
                @forelse ($this->schedule() as $event)
                    {!! __('Заплановано :command —', ['command' => '<code>'.e($event['command']).'</code>']) !!}

                    @if ($event['time'])
                        {!! __('щодня о :time за годинником :zone, а не бази.', ['time' => '<strong>'.e($event['time']).'</strong>', 'zone' => '<strong>'.e($event['zone']).'</strong>']) !!}
                    @else
                        {{ __('за виразом, який не зводиться до одного часу на добу; годинник :zone.', ['zone' => $event['zone']]) }}
                    @endif
                @empty
{{ __('Запланованих задач немає.') }}
@endforelse
            </p>

            {{-- test runs --}}
            <h3 class="adm-arch-h3" id="runs">{{ __('Два роди прогону: що доводить швидкий і що доводить браузерний') }}</h3>
            <p>{{ __('Прогонів два роди, і другий не входить у перший. Вони різні не швидкістю, а тим, що вміють довести.') }}</p>
            <table class="adm-arch-table" data-run-kinds>
                <thead><tr><th>{{ __('рід') }}</th><th>{{ __('як іде') }}</th><th>{{ __('що вміє довести') }}</th><th>{{ __('чого не доводить') }}</th><th>{{ __('ціна') }}</th></tr></thead>
                <tbody>
                    @foreach ($this->runKinds() as $kind)
                        <tr data-run-kind="{{ $kind['key'] }}">
                            <td>{{ $kind['title'] }}</td>
                            <td>{{ $kind['how'] }}</td>
                            <td>{{ $kind['can'] }}</td>
                            <td data-run-cannot>{{ $kind['cannot'] }}</td>
                            <td>{{ $kind['cost'] }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
            @php($lesson = $this->runLesson())
            <p data-run-lesson="class">{{ $lesson['class'] }}</p>
            <p data-run-lesson="history">{{ $lesson['history'] }}</p>
            <p data-run-lesson="finding">{{ $lesson['finding'] }}</p>
            @include('filament.pages.how-it-is-built.refs', ['refs' => $this->refs([$lesson['ref']])])
            <p data-run-lesson="price">{{ $lesson['price'] }}</p>
            <p data-run-lesson="rule"><strong>{{ $lesson['rule'] }}</strong></p>
        </section>

        {{-- ===== level: flows ===== --}}
        <section class="adm-arch-section" id="flows" data-level="flows">
            <h2 class="adm-arch-h2"><span class="adm-arch-level">{{ __('Рівень :n', ['n' => $this->levelNumber('flows')]) }}</span> {{ __('Потоки: що відбувається в часі') }}</h2>
            <p class="adm-arch-lead">{{ __('Попередні рівні показують, з чого складено. Цей показує, що відбувається, коли щось запускається: крок за кроком. Позначка межі на кроці означає, що тут змінюється рівень довіри, — докладніше в розділі про межі.') }}</p>

            @foreach ($this->flows() as $flow)
                <div class="adm-arch-flow" id="flow-{{ $flow['key'] }}" data-flow="{{ $flow['key'] }}">
                    <h3 class="adm-arch-h3">{{ $flow['title'] }}</h3>
                    <p>{{ $flow['lead'] }}</p>
                    <ol class="adm-arch-steps">
                        @foreach ($flow['steps'] as $step)
                            <li class="adm-arch-step" data-step>
                                <div class="adm-arch-step-body">
                                    <span class="adm-arch-step-who">{{ $step['who'] }}</span>
                                    <span class="adm-arch-step-what">{{ $step['what'] }}</span>
                                    @if ($step['cross'])
                                        <a class="adm-arch-cross" href="#boundary-{{ $step['cross'] }}" data-cross="{{ $step['cross'] }}">{{ __('перетинає межу довіри') }}</a>
                                    @endif
                                </div>
                                @unless ($loop->last)
                                    <div class="adm-arch-step-next">@include('filament.pages.how-it-is-built.arrow', ['kind' => 'down', 'title' => __('далі в часі')])</div>
                                @endunless
                            </li>
                        @endforeach
                    </ol>
                </div>
            @endforeach

            <div class="adm-arch-legend" data-legend="flows">
                <strong>{{ __('Легенда.') }}</strong>
                <span class="adm-arch-legend-item">@include('filament.pages.how-it-is-built.arrow', ['kind' => 'down', 'title' => __('далі в часі')]) {{ __('наступний крок, коли попередній завершився') }}</span>
                <span class="adm-arch-legend-item"><span class="adm-arch-cross-sample">{{ __('перетинає межу довіри') }}</span> {{ __('крок виходить за межу, де змінюється рівень довіри') }}</span>
            </div>

            {{-- cycle --}}
            <h3 class="adm-arch-h3" id="cycle">{{ __('Цикл розробки з агентами: як це влаштовано тут') }}</h3>
            <p>{{ __('Готового шаблону для такої роботи немає, тому цей шар спроєктовано тут. Його головна думка:') }} <strong>{{ __('виконавцеві дають стільки прав, скільки потрібно картці, а не скільки він просить') }}</strong>{{ __(', а все, що він зробив, лишається текстом у репозиторії.') }}</p>
            <table class="adm-arch-table" data-agents>
                <thead><tr><th>{{ __('агент') }}</th><th>{{ __('модель') }}</th><th>{{ __('інструменти') }}</th><th>{{ __('може змінювати файли й запускати оболонку') }}</th></tr></thead>
                <tbody>
                    @foreach ($this->agents() as $agent)
                        <tr data-agent="{{ $agent['name'] }}" data-agent-writes="{{ $agent['writes'] ? 'yes' : 'no' }}">
                            <td><code>{{ $agent['name'] }}</code></td>
                            <td>{{ $agent['model'] }}</td>
                            <td>{{ implode(', ', $agent['tools']) }}</td>
                            <td>{{ $agent['writes'] ? __('так') : __('ні') }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
            @php($publication = $this->publication())
            <h4 class="adm-arch-h4">{{ __('Порядок публікації') }}</h4>
            @if ($publication === null)
                <p data-publication-missing>{{ __('Порядок у CLAUDE.md не знайдено, тому з памʼяті він тут не друкується.') }}</p>
            @else
                <ol class="adm-arch-publication" data-publication>
                    @foreach ($publication as $step)
                        <li><code>{{ $step['command'] }}</code> @if ($step['note'] !== '') <span class="adm-arch-note">{{ $step['note'] }}</span> @endif</li>
                    @endforeach
                </ol>
                <p class="adm-arch-note">{{ __('Порядок обовʼязковий: дати беруться з коміта, дошка — з дат, звіт — з дошки. Перевернутий порядок дає червоне на щойно закритій картці — це не вада сторожа.') }}</p>
            @endif
        </section>

        {{-- ===== boundaries ===== --}}
        <section class="adm-arch-section" id="boundaries" data-section="boundaries">
            <h2 class="adm-arch-h2">{{ __('Межі довіри: де проходить захист') }}</h2>
            <p class="adm-arch-lead">{{ __('Захист описано не переліком «у нас є…». Кожна межа — місце, де змінюється довіра; найпильніше дивляться на те, що її перетинає, і на те, що через неї заборонено. Так видно не лише наявність захисту, а й його підставу.') }}</p>

            @foreach ($this->boundaries() as $boundary)
                <article class="adm-arch-boundary" id="boundary-{{ $boundary['key'] }}" data-boundary="{{ $boundary['key'] }}">
                    <div class="adm-arch-boundary-head">
                        <span class="adm-arch-layer-no">{{ $loop->iteration }}</span>
                        <span class="adm-arch-node">{{ $boundary['from'] }}</span>
                        @include('filament.pages.how-it-is-built.arrow', ['kind' => 'cross', 'title' => __('межа довіри')])
                        <span class="adm-arch-node">{{ $boundary['to'] }}</span>
                    </div>
                    <dl class="adm-arch-defs">
                        <dt>{{ __('Що її перетинає') }}</dt><dd data-crosses>{{ $boundary['crosses'] }}</dd>
                        <dt>{{ __('Що тут заборонено') }}</dt><dd data-forbidden>{{ $boundary['forbidden'] }}</dd>
                        <dt>{{ __('Чим це тримається') }}</dt><dd data-held>{{ $boundary['held'] }}</dd>
                    </dl>
                    @include('filament.pages.how-it-is-built.facts', ['facts' => $boundary['facts']])
                    @include('filament.pages.how-it-is-built.refs', ['refs' => $this->refs($boundary['refs'])])
                </article>
            @endforeach

            <div class="adm-arch-legend" data-legend="boundaries">
                <strong>{{ __('Легенда.') }}</strong>
                <span class="adm-arch-legend-item">@include('filament.pages.how-it-is-built.arrow', ['kind' => 'cross', 'title' => __('межа довіри')]) {{ __('бік, з якого йдуть, і бік, куди потрапляють; на межі довіра змінюється') }}</span>
            </div>
        </section>

        {{-- ===== instruments ===== --}}
        <section class="adm-arch-section" id="instruments" data-section="instruments">
            <h2 class="adm-arch-h2">{{ __('Прилади: що міряє замість людської памʼяті') }}</h2>
            <p class="adm-arch-lead">{{ __('Опис кожної команди взято з самої команди, тож він не може розійтися з нею. Прилад, якого в реєстрі немає, позначено прямо.') }}</p>
            @php($declaredByCommand = $this->instrumentDescriptions())
            <table class="adm-arch-table" data-instruments>
                <thead><tr><th>{{ __('прилад') }}</th><th>{{ __('для чого') }}</th><th>{{ __('що про себе каже') }}</th></tr></thead>
                <tbody>
                    @foreach ($this->instruments() as $instrument)
                        @php($declared = $declaredByCommand[$instrument['command']] ?? null)
                        <tr data-instrument="{{ $instrument['command'] }}" data-instrument-registered="{{ $declared === null ? 'no' : 'yes' }}">
                            <td><code>{{ $instrument['command'] }}</code></td>
                            <td>{{ $instrument['role'] }}</td>
                            <td>{{ $declared ?? __('у реєстрі команд не знайдено') }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </section>

        {{-- ===== absences ===== --}}
        <section class="adm-arch-section" id="absences" data-section="absences">
            <h2 class="adm-arch-h2">{{ __('Чого немає, і чому') }}</h2>
            <p class="adm-arch-lead">{{ __('Відсутності повчальніші за наявності, тому вони тут не як сором, а як рішення або борг із підставою. Кожну перевіряє пошук там, де це лежало б: коли річ зʼявиться, абзац сам скаже, що застарів.') }}</p>

            @foreach ($this->absences() as $absence)
                <article class="adm-arch-absence {{ $absence['found'] === [] ? '' : 'adm-arch-absence-stale' }}" id="absence-{{ $absence['key'] }}" data-absence="{{ $absence['key'] }}" data-absence-state="{{ $absence['found'] === [] ? 'absent' : 'present' }}">
                    <h3 class="adm-arch-h3">{{ $absence['title'] }}</h3>
                    @if ($absence['found'] !== [])
                        <p class="adm-arch-stale" data-stale>{{ __('Цей абзац застарів: знайдено :found. Перепишіть його.', ['found' => implode(', ', $absence['found'])]) }}</p>
                    @endif
                    <p data-why>{{ $absence['why'] }}</p>
                    @include('filament.pages.how-it-is-built.refs', ['refs' => $this->refs($absence['refs'])])
                </article>
            @endforeach
        </section>
    </div>
</x-filament-panels::page>
