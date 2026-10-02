<?php

namespace App\Modules\Customers\Filament\Resources\Clients\Pages;

use App\Modules\Customers\Filament\Resources\Clients\ClientResource;
use Filament\Resources\Pages\ListRecords;

class ListClients extends ListRecords
{
    protected static string $resource = ClientResource::class;
}
