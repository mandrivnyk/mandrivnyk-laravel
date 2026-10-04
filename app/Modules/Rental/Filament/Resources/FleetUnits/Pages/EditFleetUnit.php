<?php

namespace App\Modules\Rental\Filament\Resources\FleetUnits\Pages;

use App\Modules\Rental\Filament\Resources\FleetUnits\FleetUnitResource;
use Filament\Resources\Pages\EditRecord;

class EditFleetUnit extends EditRecord
{
    protected static string $resource = FleetUnitResource::class;

    protected function getHeaderActions(): array
    {
        return [FleetUnitResource::writeOffAction()];
    }
}
