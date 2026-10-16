<?php

namespace App\Modules\Orders\Filament\Resources\Orders\Pages;

use App\Enums\OrderCardBlock;
use App\Enums\OrderCardWidth;
use App\Enums\OrderItemColumn;
use App\Enums\OrderItemsLayout;
use App\Modules\Orders\Filament\OrderCardPresenter;
use App\Modules\Orders\Filament\Concerns\LeavesOrderNote;
use App\Modules\Orders\Filament\Concerns\TransitionsOrder;
use App\Modules\Orders\Filament\Resources\Orders\OrderResource;
use App\Modules\Orders\Models\Order;
use App\Modules\Rental\Filament\DepositActions;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Support\Facades\Auth;
use Illuminate\Database\Eloquent\Model;
use Throwable;

/**
 * Read-only by construction (P-60): the order is not written from the header.
 * The one thing written to an order from here is a status transition (P-84),
 * through the card's buttons. The header's width button (P-158, and P-289's layout button beside it) writes to the
 * user, not the order: it switches the card between narrow and full width, and
 * the choice is remembered in `users.order_card_width`. The width is drawn by the card
 * itself (OrderResource::infolist), not by the page layout: the layout is rendered
 * only on a full page load, so a class set there never changes on a button press.
 * The page stays at the panel's width.
 */
class ViewOrder extends ViewRecord
{
    use TransitionsOrder, LeavesOrderNote;

    protected static string $resource = OrderResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('cardWidth')
                ->label(fn (): string => $this->cardWidth()->switchLabel())
                ->color('gray')
                ->action(function (): void {
                    $user = Auth::user();
                    $user->order_card_width = $this->cardWidth()->other();
                    $user->save();
                    // The infolist may already be built with the old width in this request.
                    unset($this->cachedSchemas['infolist']);
                }),
            // P-289: the lines as a table or as tiles. Writes the user (`users.order_items_layout`), never the order.
            Action::make('itemsLayout')
                ->label(fn (): string => Auth::user()->orderItemsLayout()->switchLabel())
                ->tooltip(fn (): ?string => Auth::user()->orderItemsLayout() === OrderItemsLayout::Tiles ? OrderCardPresenter::TILES_ORDER_NOTE : null)
                ->color('gray')
                ->action(function (): void {
                    $user = Auth::user();
                    $user->order_items_layout = $user->orderItemsLayout()->other();
                    $user->save();
                    unset($this->cachedSchemas['infolist']);
                }),
            Action::make('resetCardBlocks')
                ->label('Типовий порядок блоків')
                ->color('gray')
                ->action(function (): void {
                    $this->storeCardBlocks(OrderCardBlock::defaultString());
                    // P-293: the reset also takes the widths back, so the grid itself changes; the infolist is rebuilt.
                    unset($this->cachedSchemas['infolist']);
                }),
            Action::make('resetItemColumns')
                ->label('Типовий порядок стовпців')
                ->color('gray')
                ->action(fn () => $this->storeItemColumns(OrderItemColumn::defaultOrder())),
        ];
    }

    /**
     * P-168: the deposit of this order is taken, returned or withheld from its card. The wiring is
     * {@see DepositActions}; the card's buttons call `mountAction('takeDeposit')` and
     * `mountAction('returnDeposit', { deposit: id })`.
     */
    public function takeDepositAction(): Action
    {
        return DepositActions::take(fn (): ?Order => Order::query()->find($this->record->getKey()), fn () => $this->refreshOrderCard());
    }

    /** P-270: the order's whole deposit back in one press. */
    public function returnAllDepositsAction(): Action
    {
        return DepositActions::returnAll(fn (): ?Order => Order::query()->find($this->record->getKey()), fn () => $this->refreshOrderCard());
    }

    public function returnDepositAction(): Action
    {
        return DepositActions::return(fn () => $this->refreshOrderCard());
    }

    public function withholdDepositAction(): Action
    {
        return DepositActions::withhold(fn () => $this->refreshOrderCard());
    }

    /**
     * P-159: the drop of a block. `$order` is the keys of the blocks as the screen now
     * shows them. Answers `true` only when the order is stored; anything else (a list
     * that is not exactly the six blocks, a failed write) is refused out loud and the
     * screen puts the blocks back (P-134, P-135).
     *
     * @param  array<int, mixed>  $order
     */
    public function reorderCardBlocks(array $order): bool
    {
        $blocks = OrderCardBlock::strict($order);

        if ($blocks === null) {
            Notification::make()->title('Порядок не збережено')->body('Блоки повернуто на місце: список не збігається з блоками картки.')->danger()->send();

            return false;
        }

        // P-293: a drop moves blocks, it never changes their widths: the widths of the stored value go with them.
        $spans = Auth::user()->orderCardSpans();

        return $this->storeCardBlocks(OrderCardBlock::implodeSpans(array_combine(
            array_map(fn (OrderCardBlock $b): string => $b->value, $blocks),
            array_map(fn (OrderCardBlock $b): int => $spans[$b->value], $blocks),
        )));
    }

    /**
     * P-293: the button of a block. 1 -> 2 -> back to 1; the order stays. Answers `true` only when it is
     * stored; an unknown block is refused out loud and nothing is written.
     */
    public function cycleCardBlockSpan(string $block): bool
    {
        $known = OrderCardBlock::tryFrom($block);

        if ($known === null) {
            Notification::make()->title('Ширину не збережено')->body('Такого блока на картці немає.')->danger()->send();

            return false;
        }

        $spans = Auth::user()->orderCardSpans();
        $spans[$known->value] = OrderCardBlock::nextSpan($spans[$known->value]);

        $stored = $this->storeCardBlocks(OrderCardBlock::implodeSpans($spans));
        // The infolist was built, in this very request, with the old widths (the press is a mounted action of it).
        unset($this->cachedSchemas['infolist']);

        return $stored;
    }

    private function storeCardBlocks(string $stored): bool
    {
        $user = Auth::user();
        $previous = $user->getRawOriginal('order_card_blocks');

        try {
            $user->order_card_blocks = $stored;
            $user->save();
        } catch (Throwable $e) {
            report($e);
            $user->order_card_blocks = $previous;
            $user->syncOriginal();
            Notification::make()->title('Порядок не збережено')->body('Блоки повернуто на місце. Спробуйте ще раз.')->danger()->send();

            return false;
        }

        return true;
    }

    /**
     * P-283: the drop of a column of the "Позиції" block. `$order` is the keys of the eight columns as
     * the screen now shows them. Answers `true` only when the order is stored; anything else (a list that
     * is not exactly the eight columns, a failed write) is refused out loud and the screen puts the
     * columns back (P-134, P-135).
     *
     * @param  array<int, mixed>  $order
     */
    public function reorderItemColumns(array $order): bool
    {
        $columns = OrderItemColumn::strict($order);

        if ($columns === null) {
            Notification::make()->title('Порядок не збережено')->body('Стовпці повернуто на місце: список не збігається зі стовпцями блоку.')->danger()->send();

            return false;
        }

        return $this->storeItemColumns($columns);
    }

    /** @param  list<OrderItemColumn>  $columns */
    private function storeItemColumns(array $columns): bool
    {
        $user = Auth::user();
        $previous = $user->getRawOriginal('order_item_columns');

        try {
            $user->order_item_columns = OrderItemColumn::implode($columns);
            $user->save();
        } catch (Throwable $e) {
            report($e);
            $user->order_item_columns = $previous;
            $user->syncOriginal();
            Notification::make()->title('Порядок не збережено')->body('Стовпці повернуто на місце. Спробуйте ще раз.')->danger()->send();

            return false;
        }

        // The infolist may already be built with the old order in this request.
        unset($this->cachedSchemas['infolist']);

        return true;
    }

    private function cardWidth(): OrderCardWidth
    {
        return Auth::user()->orderCardWidth();
    }

    /**
     * Everything the four blocks read is loaded here, once: the number of
     * queries must not grow with the number of items or events.
     */
    protected function resolveRecord(int|string $key): Model
    {
        return OrderResource::loadCard(parent::resolveRecord($key))->load('deposits.heldBy', 'deposits.returnedBy', 'deposits.withheldFleetUnit');
    }

    protected function transitionOrder(): ?Order
    {
        return Order::query()->find($this->record->getKey());
    }

    protected function refreshOrderCard(): void
    {
        $this->record = OrderResource::loadCard(Order::query()->findOrFail($this->record->getKey()))->load('deposits.heldBy', 'deposits.returnedBy', 'deposits.withheldFleetUnit');

        // The infolist was built with the record the request started with
        // (the action's own lookup builds it): drop it so it is rebuilt around
        // the one just loaded, status and journal together.
        unset($this->cachedSchemas['infolist']);
    }
}
