<?php

namespace App\Modules\Rental\Filament\Resources\RentalCategories\Pages;

use App\Modules\Rental\Filament\Resources\RentalCategories\RentalCategoryResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListRentalCategories extends ListRecords
{
    protected static string $resource = RentalCategoryResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
