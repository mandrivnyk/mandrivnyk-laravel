<?php

namespace App\Modules\Orders\Filament\Resources\Orders\Pages;

use App\Enums\OrderCardBlock;
use App\Enums\OrderCardWidth;
use App\Modules\Orders\Filament\Concerns\TransitionsOrder;
use App\Modules\Orders\Filament\Resources\Orders\OrderResource;
use App\Modules\Orders\Models\Order;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Support\Facades\Auth;
use Illuminate\Database\Eloquent\Model;
use Throwable;

/**
 * Read-only by construction (P-60): the order is not written from the header.
 * The one thing written to an order from here is a status transition (P-84),
 * through the card's buttons. The header's only button (P-158) writes to the
 * user, not the order: it switches the card between narrow and full width, and
 * the choice is remembered in `users.order_card_width`. The width is drawn by the card
 * itself (OrderResource::infolist), not by the page layout: the layout is rendered
 * only on a full page load, so a class set there never changes on a button press.
 * The page stays at the panel's width.
 */
class ViewOrder extends ViewRecord
{
    use TransitionsOrder;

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
            Action::make('resetCardBlocks')
                ->label('Типовий порядок блоків')
                ->color('gray')
                ->action(fn () => $this->storeCardBlocks(OrderCardBlock::defaultOrder())),
        ];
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

        return $this->storeCardBlocks($blocks);
    }

    /** @param  list<OrderCardBlock>  $blocks */
    private function storeCardBlocks(array $blocks): bool
    {
        $user = Auth::user();
        $previous = $user->getRawOriginal('order_card_blocks');

        try {
            $user->order_card_blocks = OrderCardBlock::implode($blocks);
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
        return OrderResource::loadCard(parent::resolveRecord($key));
    }

    protected function transitionOrder(): ?Order
    {
        return Order::query()->find($this->record->getKey());
    }

    protected function refreshOrderCard(): void
    {
        $this->record = OrderResource::loadCard(Order::query()->findOrFail($this->record->getKey()));

        // The infolist was built with the record the request started with
        // (the action's own lookup builds it): drop it so it is rebuilt around
        // the one just loaded, status and journal together.
        unset($this->cachedSchemas['infolist']);
    }
}
