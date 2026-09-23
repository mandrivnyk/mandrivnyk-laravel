<?php

namespace App\Modules\Rental\Filament\Resources\RentalProducts\Pages;

use App\Modules\Rental\Filament\Resources\RentalProducts\RentalProductResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListRentalProducts extends ListRecords
{
    protected static string $resource = RentalProductResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
