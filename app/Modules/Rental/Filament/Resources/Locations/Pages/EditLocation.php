<?php

namespace App\Modules\Rental\Filament\Resources\Locations\Pages;

use App\Modules\Rental\Deletion\DeletionGuard;
use App\Modules\Rental\Filament\Resources\Locations\LocationResource;
use App\Modules\Rental\Models\Location;
use Filament\Actions\DeleteAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;

class EditLocation extends EditRecord
{
    use AnnouncesTownChange;

    protected static string $resource = LocationResource::class;

    /**
     * docs/tasks/P-24-delete-guards.md, "Локація": seven RESTRICT relations,
     * all of them today empty on the real data — named with counts instead
     * of the 500 the card describes for the other two entities.
     */
    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make()
                ->before(function (Location $record, DeleteAction $action): void {
                    $check = DeletionGuard::forLocation($record);

                    if (! $check->isBlocked()) {
                        return;
                    }

                    Notification::make()
                        ->danger()
                        ->title(__('Неможливо видалити локацію'))
                        ->body($check->blockersSentence())
                        ->send();

                    $action->halt();
                }),
        ];
    }
}
