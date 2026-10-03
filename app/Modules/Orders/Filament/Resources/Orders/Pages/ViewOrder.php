<?php

namespace App\Modules\Orders\Filament\Resources\Orders\Pages;

use App\Modules\Orders\Filament\Concerns\TransitionsOrder;
use App\Modules\Orders\Filament\Resources\Orders\OrderResource;
use App\Modules\Orders\Models\Order;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Database\Eloquent\Model;

/**
 * Read-only by construction (P-60): no header actions at all. The one thing
 * written from here is a status transition (P-84), through the card's buttons.
 */
class ViewOrder extends ViewRecord
{
    use TransitionsOrder;

    protected static string $resource = OrderResource::class;

    protected function getHeaderActions(): array
    {
        return [];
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
