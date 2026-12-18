<?php

namespace App\Modules\Rental\Filament\Resources\BoardMarks\Pages;

use App\Modules\Rental\Exceptions\BoardMarksAreFixed;
use App\Modules\Rental\Filament\Resources\BoardMarks\BoardMarkResource;
use Filament\Resources\Pages\ListRecords;

class ListBoardMarks extends ListRecords
{
    protected static string $resource = BoardMarkResource::class;

    public function getSubheading(): string
    {
        return __(BoardMarksAreFixed::MESSAGE);
    }
}
