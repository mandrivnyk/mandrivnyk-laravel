<?php

namespace App\Modules\Customers\Filament\Resources\Clients\Pages;

use App\Modules\Customers\Filament\Resources\Clients\ClientResource;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Database\Eloquent\Model;

/** Read-only by construction (P-61): no header actions at all. */
class ViewClient extends ViewRecord
{
    protected static string $resource = ClientResource::class;

    protected function getHeaderActions(): array
    {
        return [];
    }

    /** Everything the card reads is loaded here, once: queries do not grow with orders. */
    protected function resolveRecord(int|string $key): Model
    {
        return parent::resolveRecord($key)->load([
            'legacyLinks' => fn ($query) => $query->orderBy('source')->orderBy('legacy_contact_id'),
            'orders' => fn ($query) => $query->orderByDesc('created_at')->orderByDesc('id'),
        ]);
    }
}
