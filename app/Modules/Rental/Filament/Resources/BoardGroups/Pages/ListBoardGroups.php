<?php

namespace App\Modules\Rental\Filament\Resources\BoardGroups\Pages;

use App\Modules\Rental\Filament\Resources\BoardGroups\BoardGroupResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListBoardGroups extends ListRecords
{
    protected static string $resource = BoardGroupResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
