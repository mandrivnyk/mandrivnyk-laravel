<?php

namespace App\Modules\Orders\Filament\Concerns;

use App\Modules\Orders\Actions\LeaveOrderNote;
use App\Modules\Orders\Models\Order;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Gate;

/**
 * P-220 / P-251: the card's "Лишити запис". Filament wiring only; the write and the actor are
 * {@see LeaveOrderNote}'s. There is no modal: the field unfolds under the button in the browser (Alpine, in
 * events.blade.php) and only its "Записати" calls `mountAction('leaveNote', { text })`. The action has no form of
 * its own, so it runs inside `mountAction`; the text arrives as an argument and is checked here. The note is
 * written by that call and by nothing else: never when the card is opened or the field unfolded (P-194).
 *
 * Needs the host page's {@see TransitionsOrder} (the order it shows and the
 * refresh of the card).
 */
trait LeavesOrderNote
{
    public function leaveNoteAction(): Action
    {
        return Action::make('leaveNote')
            ->label(fn () => __('Лишити запис'))
            ->action(function (array $arguments): void {
                $order = $this->transitionOrder();

                if ($order === null) {
                    Notification::make()->danger()->title(__('Не вдалося записати'))->send();

                    return;
                }

                // P-238: not the only door today (the page re-checks the same role on each request); this is the one that applies when `leaveNote` parts from `viewAny`. OrderActionsAskThePolicyTest. P-251: asked on the press of "Записати", not only hidden with the button.
                Gate::authorize('leaveNote', $order);

                $text = is_string($arguments['text'] ?? null) ? trim($arguments['text']) : '';

                if ($text === '') {
                    Notification::make()->danger()->title(__('Запис порожній'))->body(__('Напишіть текст запису.'))->send();

                    return;
                }
                if (mb_strlen($text) > LeaveOrderNote::MAX_LENGTH) {
                    Notification::make()->danger()->title(__('Запис задовгий'))->body(__('Найбільше :max символів.', ['max' => LeaveOrderNote::MAX_LENGTH]))->send();

                    return;
                }

                (new LeaveOrderNote)($order, auth()->user(), $text);

                $this->refreshOrderCard();

                Notification::make()->success()->title(__('Запис додано до журналу'))->send();

                $this->dispatch('order-note-saved');
            });
    }
}
