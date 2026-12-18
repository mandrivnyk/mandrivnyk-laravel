<?php

namespace App\Modules\Customers\Filament\Resources\Clients\Pages;

use App\Modules\Customers\Claim\ClaimClosures;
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
        // P-432: and how many numbers are shut for an account - nobody asked the manager about them, so the button says so
        $shut = count(ClaimClosures::all());
        $label = __('Заявки на історію').($waiting + $shut === 0 ? '' : ': '.implode(', ', array_filter([$waiting > 0 ? __('чекають :n', ['n' => $waiting]) : null, $shut > 0 ? __('закритих номерів :n', ['n' => $shut]) : null])));

        return [
            Action::make('claimsAwaiting')
                ->label($label)
                ->color($waiting + $shut === 0 ? 'gray' : 'warning')
                ->url(ClientResource::getUrl('claims')),
        ];
    }
}
