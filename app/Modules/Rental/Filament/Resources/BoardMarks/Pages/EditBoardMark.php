<?php

namespace App\Modules\Rental\Filament\Resources\BoardMarks\Pages;

use App\Modules\Rental\Exceptions\BoardMarksAreFixed;
use App\Modules\Rental\Filament\Resources\BoardMarks\BoardMarkResource;
use Filament\Resources\Pages\EditRecord;

class EditBoardMark extends EditRecord
{
    protected static string $resource = BoardMarkResource::class;

    public function getSubheading(): string
    {
        return __(BoardMarksAreFixed::MESSAGE);
    }
}
