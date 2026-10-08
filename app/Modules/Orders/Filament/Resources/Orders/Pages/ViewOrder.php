<?php

namespace App\Modules\Orders\Filament\Resources\Orders\Pages;

use App\Enums\OrderCardWidth;
use App\Modules\Orders\Filament\Concerns\TransitionsOrder;
use App\Modules\Orders\Filament\Resources\Orders\OrderResource;
use App\Modules\Orders\Models\Order;
use Filament\Actions\Action;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Enums\Width;
use Illuminate\Support\Facades\Auth;
use Illuminate\Database\Eloquent\Model;

/**
 * Read-only by construction (P-60): the order is not written from the header.
 * The one thing written to an order from here is a status transition (P-84),
 * through the card's buttons. The header's only button (P-158) writes to the
 * user, not the order: it switches the card between narrow and full width, and
 * the choice is remembered in `users.order_card_width`.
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
                }),
        ];
    }

    private function cardWidth(): OrderCardWidth
    {
        return Auth::user()->orderCardWidth();
    }

    public function getMaxContentWidth(): Width|string|null
    {
        return $this->cardWidth()->contentWidth();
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
