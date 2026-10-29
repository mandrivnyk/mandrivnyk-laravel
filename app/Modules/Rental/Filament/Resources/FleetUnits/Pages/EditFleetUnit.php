<?php

namespace App\Modules\Rental\Filament\Resources\FleetUnits\Pages;

use App\Modules\Rental\Filament\Resources\FleetUnits\FleetUnitResource;
use App\Modules\Rental\Journal\FleetUnitEditJournal;
use App\Modules\Rental\Models\FleetUnit;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class EditFleetUnit extends EditRecord
{
    protected static string $resource = FleetUnitResource::class;

    protected function getHeaderActions(): array
    {
        return [FleetUnitResource::writeOffAction()];
    }

    /**
     * P-551: a save of the card leaves a record of what it changed. The event is written in the same transaction as the
     * save, and only here (the form), not by a model hook: the actions write their own events and must not write two.
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        /** @var FleetUnit $record */
        return DB::transaction(function () use ($record, $data): Model {
            $before = FleetUnitEditJournal::snapshot($record);
            $record->update($data);
            FleetUnitEditJournal::record($record, $before, auth()->user());

            return $record;
        });
    }
}
