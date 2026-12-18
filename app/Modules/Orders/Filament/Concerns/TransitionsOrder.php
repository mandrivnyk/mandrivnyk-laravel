<?php

namespace App\Modules\Orders\Filament\Concerns;

use App\Modules\Orders\Actions\TransitionOrder;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Exceptions\ImportedOrderIsReadOnly;
use App\Modules\Orders\Filament\OrderCardPresenter;
use App\Modules\Orders\Models\Order;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Gate;

/**
 * docs/tasks/P-84-transition-buttons.md: the one place on the card where an
 * order changes status. Filament wiring only: the write, the actor and the
 * refusal of an imported order are {@see TransitionOrder}'s (P-83, P-85). The
 * card's buttons call `mountAction('transition', { status: 'issued' })`;
 * `$arguments['status']` comes back from the browser, so it is parsed with
 * `tryFrom` and the role is checked here as well as in the template.
 *
 * No rules are added by the screen: any status into any other.
 */
trait TransitionsOrder
{
    /** The order the card currently shows, read fresh; null when none. */
    abstract protected function transitionOrder(): ?Order;

    /** Drops what the page cached so the card, journal included, renders the new state. */
    abstract protected function refreshOrderCard(): void;

    public function transitionAction(): Action
    {
        return Action::make('transition')
            ->label(fn () => __('Змінити статус'))
            ->modalHeading(function (array $arguments): string {
                $to = OrderStatus::tryFrom((string) ($arguments['status'] ?? ''));

                return $to === null ? __('Змінити статус') : __('Перевести в стан «:status»', ['status' => OrderCardPresenter::statusLabel($to)]);
            })
            ->modalSubmitActionLabel(__('Перевести'))
            ->schema([
                Textarea::make('note')
                    ->label(fn () => __('Примітка'))
                    ->helperText(__('Необовʼязково. Потрапить у журнал поруч із переходом.'))
                    ->rows(2)
                    ->maxLength(255),
            ])
            ->action(function (array $arguments, array $data): void {
                $order = $this->transitionOrder();
                $to = OrderStatus::tryFrom((string) ($arguments['status'] ?? ''));

                if ($order === null || $to === null) {
                    Notification::make()->danger()->title(__('Не вдалося змінити статус'))->send();

                    return;
                }

                // P-238: not the only door today (the page re-checks the same role on each request); this is the one that applies when `transition` parts from `viewAny`. OrderActionsAskThePolicyTest.
                Gate::authorize('transition', $order);

                try {
                    $event = (new TransitionOrder)($order, $to, auth()->user(), filled($data['note'] ?? null) ? trim($data['note']) : null);
                } catch (ImportedOrderIsReadOnly $e) {
                    Notification::make()->danger()->title(__('Статус перенесеного замовлення не змінюється'))->body($e->translated())->persistent()->send();

                    return;
                }

                $this->refreshOrderCard();

                if ($event === null) {
                    Notification::make()->warning()->title(__('Замовлення вже в стані «:status»', ['status' => OrderCardPresenter::statusLabel($to)]))->send();

                    return;
                }

                Notification::make()->success()->title(__('Статус змінено на «:status»', ['status' => OrderCardPresenter::statusLabel($to)]))->send();
            });
    }
}
