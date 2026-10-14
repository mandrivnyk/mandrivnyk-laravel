{{--
    P-278: block "Виправлення даних". `$journal` is ClientJournal::about(): who corrected the name or
    phone, when, from what to what, and from which order. Styling: the card's own fi-clients-* classes
    (no inline styles, no utility classes: ADR 0019). Time through ShopTime (P-237), never ->format().
--}}
@php
    use App\Modules\Orders\Filament\OrderCardPresenter as O;
    use App\Modules\Orders\Filament\Resources\Orders\OrderResource;

    $lines = $journal['lines'];
@endphp

@if ($lines->isEmpty())
    <p class="fi-clients-muted" data-client-journal-empty>Виправлень немає. Журнал ведеться з появою цієї таблиці, і про давніші правки ми не знаємо.</p>
@else
    <table class="fi-clients-table adm-rows" data-client-journal>
        <thead>
            <tr><th>Коли</th><th>Хто</th><th>Що виправлено</th><th>Із замовлення</th></tr>
        </thead>
        <tbody>
            @foreach ($lines as $line)
                <tr>
                    <td>{{ \App\Modules\Rental\ShopTime::format($line->occurred_at) }}</td>
                    <td>{{ $line->actorLabel() }}</td>
                    <td>{{ $line->sentence() }}</td>
                    <td>
                        @if ($line->order === null)
                            <span class="fi-clients-muted">замовлення вилучено</span>
                        @else
                            <a href="{{ OrderResource::getUrl('view', ['record' => $line->order]) }}">{{ O::numberLabel($line->order->number, long: false) ?? O::NUMBER_NONE }}</a>
                        @endif
                    </td>
                </tr>
            @endforeach
        </tbody>
    </table>
    @if ($journal['more'] > 0)
        <p class="fi-clients-muted">і ще {{ $journal['more'] }} старіших записів</p>
    @endif
@endif
