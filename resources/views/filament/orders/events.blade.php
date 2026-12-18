{{--
    docs/tasks/P-60-orders-admin.md: block "Події", straight from
    order_events. A missing actor is an empty cell, not "система" and not a
    name: migrated history never recorded who did it.
    P-63: an event without a transition (a comment, an edit) shows its type,
    P-75: in Ukrainian, from the presenter; a legacy employee is a generic word, never a name;
    P-265: the wrapper `adm-ord-journal` (the <table> tag itself is untouched: tests match it literally) gives the spare width to the last column, this table alone;
    the note is always escaped ({{ }}), never raw: one legacy comment holds HTML.
--}}
@php
    use App\Modules\Orders\Filament\OrderCardPresenter as P;
@endphp

@if ($order->events->isEmpty())
    <p class="fi-orders-muted">{{ __('Подій немає.') }}</p>
@else
    <div class="adm-rows">
    <div class="adm-ord-journal">
    <table class="fi-orders-table">
        <thead>
            <tr><th>{{ __('Коли') }}</th><th>{{ __('Що') }}</th><th>{{ __('Хто') }}</th><th>{{ __('Примітка') }}</th></tr>
        </thead>
        <tbody>
            @foreach ($order->events->sortBy([['occurred_at', 'asc'], ['id', 'asc']]) as $event)
                <tr>
                    <td>{{ \App\Modules\Rental\ShopTime::format($event->occurred_at) }}</td>
                    <td>
                        @if ($event->to_status === null)
                            {{ P::eventTypeLabel($event->type) }}
                        @elseif ($event->from_status === null)
                            {{ __('Створено зі статусом «:status»', ['status' => P::statusLabel($event->to_status)]) }}
                        @else
                            {{ P::statusLabel($event->from_status) }} → {{ P::statusLabel($event->to_status) }}
                        @endif
                    </td>
                    <td class="fi-orders-actor">{{ P::actorLabel($event, $order) }}</td>
                    <td>{{ $event->note ?: '—' }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
    </div>
    </div>
@endif

{{-- P-220: what a "Хто" cell without a name means, in words; once per kind, not per row. --}}
@foreach (P::actorNotes($order) as $actorNote)
    <p class="adm-ord-actor-note" data-journal-actor-note>{{ $actorNote }}</p>
@endforeach

{{--
    P-220 / P-251: a note by the manager. The button UNFOLDS a field right under it, in this block (the earlier notes
    stay in sight above); there is no modal. Opening, typing and cancelling are Alpine's alone: nothing is sent
    and nothing is stored (P-194), so there is no `wire:model` on the field and no `wire:click` on those two.
    Only "Записати" calls the server, with the text, and the server asks the policy again (LeavesOrderNote).
    The folded state is Alpine's and starts folded; `wire:key` carries the order, so another order is a new
    element and does not inherit an open field (the way of the items block, P-250). Imported orders take it too (P-222).
--}}
@can('leaveNote', $order)
    <div class="adm-ord-journal-note" wire:key="order-note-{{ $order->id }}" x-data="{ open: false, text: '' }" x-on:order-note-saved.window="open = false; text = ''">
        <button type="button" class="adm-ord-journal-note__button" data-leave-note x-on:click="open = true; $nextTick(() => $refs.note.focus())" x-bind:aria-expanded="open.toString()" aria-expanded="false">{{ __(P::NOTE_BUTTON) }}</button>
        <div class="adm-ord-journal-note__field" data-note-field x-show="open" x-cloak>
            <textarea class="adm-ord-journal-note__text" data-note-text x-ref="note" x-model="text" rows="3" maxlength="{{ \App\Modules\Orders\Actions\LeaveOrderNote::MAX_LENGTH }}" aria-label="{{ __('Запис') }}"></textarea>
            <p class="adm-ord-journal-note__hint">{{ __('Потрапить у журнал із вашим імʼям і часом. Змінити чи видалити запис не можна: помилилися — напишіть наступний.') }}</p>
            <div class="adm-ord-journal-note__buttons">
                <button type="button" class="adm-ord-journal-note__button" data-note-save x-bind:disabled="text.trim() === ''" disabled x-on:click="$wire.mountAction('leaveNote', { text: text })">{{ __('Записати') }}</button>
                <button type="button" class="adm-ord-journal-note__button adm-ord-journal-note__button--quiet" data-note-cancel x-on:click="open = false; text = ''">{{ __('Скасувати') }}</button>
            </div>
        </div>
    </div>
@endcan

{{-- P-74: a statement about the journal of a migrated order; keyed on legacy_id in the presenter. --}}
@if (($journalNote = P::journalNote($order)) !== null)
    <p class="fi-orders-journal-note">{{ $journalNote }}</p>
@endif
