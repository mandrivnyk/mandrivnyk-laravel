<?php

namespace App\Modules\Customers\Filament\Resources\Clients\Pages;

use App\Modules\Customers\Filament\Resources\Clients\ClientResource;
use App\Modules\Customers\Models\AccountClaim;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;

class ListClients extends ListRecords
{
    protected static string $resource = ClientResource::class;

    protected function getHeaderActions(): array
    {
        // P-431: the way to the one list of claims that wait for a person, with how many there are.
        $waiting = AccountClaim::query()->awaiting()->count();

        return [
            Action::make('claimsAwaiting')
                ->label($waiting === 0 ? 'Заявки на історію' : "Заявки на історію, що чекають: $waiting")
                ->color($waiting === 0 ? 'gray' : 'warning')
                ->url(ClientResource::getUrl('claims')),
        ];
    }
}
