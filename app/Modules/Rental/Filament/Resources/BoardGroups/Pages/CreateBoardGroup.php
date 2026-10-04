<?php

namespace App\Modules\Rental\Filament\Resources\BoardGroups\Pages;

use App\Modules\Rental\Filament\Resources\BoardGroups\BoardGroupResource;
use Filament\Resources\Pages\CreateRecord;

class CreateBoardGroup extends CreateRecord
{
    protected static string $resource = BoardGroupResource::class;
}
