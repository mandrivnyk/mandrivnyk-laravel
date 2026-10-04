<?php

namespace App\Modules\Rental\Filament\Resources\CatalogueCategories\Pages;

use App\Modules\Rental\Filament\Resources\CatalogueCategories\CatalogueCategoryResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListCatalogueCategories extends ListRecords
{
    protected static string $resource = CatalogueCategoryResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label('Створити категорію'),
        ];
    }
}
