<?php

namespace App\Modules\Rental\Filament\Resources\FleetUnits\Pages;

use App\Modules\Rental\Filament\Resources\FleetUnits\FleetUnitResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListFleetUnits extends ListRecords
{
    protected static string $resource = FleetUnitResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
