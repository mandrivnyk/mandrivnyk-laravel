<?php

namespace App\Modules\Orders\Filament\Resources\Orders\Pages;

use App\Modules\Orders\Filament\Resources\Orders\OrderResource;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Enums\Width;
use Illuminate\Database\Eloquent\Model;

/** Read-only by construction (P-60): no header actions at all. */
class ViewOrder extends ViewRecord
{
    protected static string $resource = OrderResource::class;

    /** P-65: the same full width as the catalogue screen; the items table is wide. */
    protected Width|string|null $maxContentWidth = Width::Full;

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
        return parent::resolveRecord($key)->load([
            'customer',
            'items' => fn ($query) => $query->orderBy('id'),
            'items.rentalBooking',
            'events' => fn ($query) => $query->orderBy('occurred_at')->orderBy('id'),
            'events.actor',
        ]);
    }
}
