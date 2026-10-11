<?php

namespace App\Modules\Orders\Filament\Concerns;

use App\Modules\Orders\Actions\LeaveOrderNote;
use App\Modules\Orders\Exceptions\ImportedOrderIsReadOnly;
use App\Modules\Orders\Models\Order;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Gate;

/**
 * P-220: the card's "Лишити запис". Filament wiring only; the write, the actor
 * and the refusal of an imported order are {@see LeaveOrderNote}'s. The button
 * calls `mountAction('leaveNote')`; the note is written when the modal is
 * submitted, never when the card is opened (P-194).
 *
 * Needs the host page's {@see TransitionsOrder} (the order it shows and the
 * refresh of the card).
 */
trait LeavesOrderNote
{
    public function leaveNoteAction(): Action
    {
        return Action::make('leaveNote')
            ->label('Лишити запис')
            ->modalHeading('Запис у журналі')
            ->modalSubmitActionLabel('Записати')
            ->schema([
                Textarea::make('text')
                    ->label('Запис')
                    ->helperText('Потрапить у журнал із вашим імʼям і часом. Змінити чи видалити запис не можна: помилилися — напишіть наступний.')
                    ->rows(3)
                    ->required()
                    ->maxLength(LeaveOrderNote::MAX_LENGTH),
            ])
            ->action(function (array $data): void {
                $order = $this->transitionOrder();

                if ($order === null) {
                    Notification::make()->danger()->title('Не вдалося записати')->send();

                    return;
                }

                Gate::authorize('leaveNote', $order);

                try {
                    (new LeaveOrderNote)($order, auth()->user(), (string) ($data['text'] ?? ''));
                } catch (ImportedOrderIsReadOnly $e) {
                    Notification::make()->danger()->title('У журнал перенесеного замовлення записати не можна')->body($e->getMessage())->persistent()->send();

                    return;
                }

                $this->refreshOrderCard();

                Notification::make()->success()->title('Запис додано до журналу')->send();
            });
    }
}
