<?php

namespace App\Modules\Rental\Filament\Resources\BoardGroups\Pages;

use App\Modules\Rental\Filament\Resources\BoardGroups\BoardGroupResource;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditBoardGroup extends EditRecord
{
    protected static string $resource = BoardGroupResource::class;

    /** Deleting a group only moves its categories to "Все інше": no product or category is touched. */
    protected function getHeaderActions(): array
    {
        return [DeleteAction::make()];
    }
}
