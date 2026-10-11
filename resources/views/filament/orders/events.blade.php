{{--
    docs/tasks/P-60-orders-admin.md: block "Події", straight from
    order_events. A missing actor is an empty cell, not "система" and not a
    name: migrated history never recorded who did it.
    P-63: an event without a transition (a comment, an edit) shows its type,
    P-75: in Ukrainian, from the presenter; a legacy employee is a generic word, never a name;
    the note is always escaped ({{ }}), never raw: one legacy comment holds HTML.
--}}
@php
    use App\Modules\Orders\Filament\OrderCardPresenter as P;
@endphp

@if ($order->events->isEmpty())
    <p class="fi-orders-muted">Подій немає.</p>
@else
    <table class="fi-orders-table">
        <thead>
            <tr><th>Коли</th><th>Що</th><th>Хто</th><th>Примітка</th></tr>
        </thead>
        <tbody>
            @foreach ($order->events->sortBy([['occurred_at', 'asc'], ['id', 'asc']]) as $event)
                <tr>
                    <td>{{ $event->occurred_at?->format('d.m.Y H:i') }}</td>
                    <td>
                        @if ($event->to_status === null)
                            {{ P::eventTypeLabel($event->type) }}
                        @elseif ($event->from_status === null)
                            Створено зі статусом «{{ P::statusLabel($event->to_status) }}»
                        @else
                            {{ P::statusLabel($event->from_status) }} → {{ P::statusLabel($event->to_status) }}
                        @endif
                    </td>
                    <td class="fi-orders-actor">{{ P::actorLabel($event) }}</td>
                    <td>{{ $event->note ?: '—' }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
@endif

{{-- P-220: what a "Хто" cell without a name means, in words; once per kind, not per row. --}}
@foreach (P::actorNotes($order) as $actorNote)
    <p class="adm-ord-actor-note" data-journal-actor-note>{{ $actorNote }}</p>
@endforeach

{{--
    P-220: a note by the manager. A press of the button opens the form; the card
    itself writes nothing. An imported order gets the reason instead of the button
    (the reconciliation of the import owns its journal), as the status buttons do.
--}}
@if (($noteRefusal = P::noteRefusal($order)) !== null)
    <p class="fi-orders-transition-refusal" data-journal-note-refusal>{{ $noteRefusal }}</p>
@else
    @can('leaveNote', $order)
        <div class="adm-ord-journal-note">
            <button type="button" class="adm-ord-journal-note__button" data-leave-note wire:click="mountAction('leaveNote')">{{ P::NOTE_BUTTON }}</button>
        </div>
    @endcan
@endif

{{-- P-74: a statement about the journal of a migrated order; keyed on legacy_id in the presenter. --}}
@if (($journalNote = P::journalNote($order)) !== null)
    <p class="fi-orders-journal-note">{{ $journalNote }}</p>
@endif
