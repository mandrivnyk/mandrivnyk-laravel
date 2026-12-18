{{--
    The card of this page (see the page class, docs/tasks/P-383). The instruction itself is NOT in this file: it is the
    document named by documentPath(), rendered as the cards of Розробка are. NO DIGIT is typed here; every number comes
    from App\Support\Project\NewProjectGuide. Own CSS (resources/css/filament/new-project.css, `adm-np-`), no Tailwind
    utilities, no colour of ours, no comments inside HTML attributes, no script.
--}}
<x-filament-panels::page data-toc>
    @php($reading = $this->reading())
    <div class="adm-np" data-new-project data-state="{{ $reading['state'] }}">

        @if ($reading['state'] === 'no-document')
            <div class="adm-np-notice" data-new-project-missing>
                <p><strong>{{ __('Документа немає.') }}</strong> {!! __('Інструкція читається з файла :path, і цього файла на диску нема, тож читати нічого. Сторінка нічого не вигадує замість нього.', ['path' => '<code>'.e($this->documentPath()).'</code>']) !!}</p>
            </div>
        @else
            @php($figures = $this->figures($reading['text']))

            <div class="adm-np-notice" data-new-project-snapshot>
                @if ($reading['state'] === 'full')
                    <p><strong>{{ __('Знімок документа: :date.', ['date' => $reading['date']]) }}</strong> {{ __('Цю дату взято з самого документа. Числа в тексті застигли на ній навмисно; нижче вони стоять поруч із нинішніми, і кожне підписане.') }}</p>
                @elseif ($reading['dates'] === [])
                    <p><strong>{{ __('Дати знімка в документі не знайдено, порівнювати нема з чим.') }}</strong> {{ __('Нинішні числа показані нижче, а наскільки вони відійшли від числа в документі, сторінка не каже.') }}</p>
                @else
                    <p><strong>{{ __('Документ називає різні дати знімка (:dates), порівнювати нема з чим.', ['dates' => implode(', ', $reading['dates'])]) }}</strong>
                        {{ __('Нинішні числа показані нижче; яка з дат правильна, мусить вирішити автор документа.') }}</p>
                @endif
            </div>

            <section class="adm-np-section" data-new-project-figures>
                <h2 class="adm-np-heading">{{ __('Числа: у документі й зараз') }}</h2>
                <div class="adm-np-figures">
                    <div class="adm-np-figure adm-np-figure-head">
                        <span>{{ __('Що') }}</span>
                        <span>{{ $reading['state'] === 'full' ? __('У документі станом на :date', ['date' => $reading['date']]) : __('У документі') }}</span>
                        <span>{{ __('Зараз') }}</span>
                        <span>{{ __('Різниця') }}</span>
                    </div>
                    @foreach ($figures as $figure)
                        <div class="adm-np-figure" data-figure="{{ $figure['key'] }}">
                            <span class="adm-np-figure-label">{{ $figure['label'] }}<small class="adm-np-source">{{ $figure['source'] }}</small></span>
                            <span data-figure-snapshot>
                                @if ($reading['state'] !== 'full')
                                    <span class="adm-np-muted">{{ __('порівняння неможливе') }}</span>
                                @elseif ($figure['snapshot'] === null)
                                    <span class="adm-np-muted">{{ __('у документі не знайдено') }}</span>
                                @else
                                    <strong>{{ $figure['snapshot'] }}</strong>
                                @endif
                            </span>
                            <span data-figure-live><strong>{{ $figure['live'] }}</strong></span>
                            <span data-figure-diff>
                                @if ($reading['state'] === 'full' && $figure['snapshot'] !== null)
                                    @if ($figure['live'] === $figure['snapshot'])
                                        {{ __('збігається') }}
                                    @else
                                        {{ $figure['live'] > $figure['snapshot'] ? '+' : '−' }}{{ abs($figure['live'] - $figure['snapshot']) }}
                                    @endif
                                @endif
                            </span>
                        </div>
                    @endforeach
                </div>
            </section>

            <section class="adm-np-section" data-new-project-text>
                <p class="adm-np-source-line">{!! __('Текст нижче — файл :path, прочитаний під час відкриття сторінки.', ['path' => '<code>'.e($this->documentPath()).'</code>']) !!}</p>
                <div class="adm-np-doc">{{ $this->documentHtml($reading['text']) }}</div>
            </section>
        @endif
    </div>
</x-filament-panels::page>
