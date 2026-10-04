<?php

namespace App\Modules\Rental\Filament\Resources\FleetUnits\Pages;

use App\Modules\Rental\Enums\FleetUnitStatus;
use App\Modules\Rental\Filament\Resources\FleetUnits\FleetUnitResource;
use Filament\Resources\Pages\CreateRecord;

class CreateFleetUnit extends CreateRecord
{
    protected static string $resource = FleetUnitResource::class;

    /**
     * A new unit is always `ready`; the form has no status field.
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data['status'] = FleetUnitStatus::Ready;

        return $data;
    }
}
