{{--
    P-279: the journal of the catalogue in a window. `$journal` is CatalogueJournal::about() (one product or
    category) or ::recent() (all of them, with the name of the subject: a deleted one has no row to open).
    Styling: the published fi-clients-* classes of the client card (P-278), loaded panel-wide; no inline
    styles, no utility classes (ADR 0019). Time through ShopTime (P-237), never ->format().
--}}
@php($lines = $journal['lines'])
@if ($lines->isEmpty())
    <p class="fi-clients-muted" data-catalogue-journal-empty>{{ __('Записів поки немає: до появи журналу зміни каталогу ніде не записувалися, і задню історію ми не вигадуємо. Імпорт з легасі сюди не пише.') }}</p>
@else
    <table class="fi-clients-table adm-rows" data-catalogue-journal>
        <thead>
            <tr>
                <th>{{ __('Коли') }}</th>
                <th>{{ __('Хто') }}</th>
                @if ($journal['withSubject'])
                    <th>{{ __('Що змінено') }}</th>
                @endif
                <th>{{ __('Що саме') }}</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($lines as $line)
                <tr>
                    <td>{{ \App\Modules\Rental\ShopTime::format($line->occurred_at) }}</td>
                    <td>{{ $line->actorLabel() }}</td>
                    @if ($journal['withSubject'])
                        <td>{{ $line->subject_label }}</td>
                    @endif
                    <td>{{ $line->sentence() }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
    @if ($journal['more'] > 0)
        <p class="fi-clients-muted">{{ __('і ще :v1 старіших записів', ['v1' => $journal['more']]) }}</p>
    @endif
@endif
