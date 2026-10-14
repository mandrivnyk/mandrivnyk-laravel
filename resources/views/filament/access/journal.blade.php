{{-- P-272: the journal of access in a window. Plain table with inline styles: the panel has no utility classes (ADR 0019). --}}
@php($lines = $journal['lines'])
@if ($lines->isEmpty())
    <p data-access-journal-empty>Записів поки немає: до появи журналу зміни доступу ніде не записувалися, і задню історію ми не вигадуємо.</p>
@else
    <table class="adm-rows" data-access-journal style="width: 100%; border-collapse: collapse; text-align: left;">
        <thead>
            <tr>
                <th style="padding: 4px 8px;">Коли</th>
                <th style="padding: 4px 8px;">Хто</th>
                <th style="padding: 4px 8px;">Що</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($lines as $line)
                <tr>
                    <td style="padding: 4px 8px; white-space: nowrap;">{{ \App\Modules\Rental\ShopTime::format($line->occurred_at) }}</td>
                    <td style="padding: 4px 8px;">{{ $line->actorLabel() }}</td>
                    <td style="padding: 4px 8px;">{{ $line->note }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
    @if ($journal['more'] > 0)
        <p>і ще {{ $journal['more'] }} старіших записів</p>
    @endif
@endif
