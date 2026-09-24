<?php

namespace App\Modules\Rental\Filament\Resources\CatalogueCategories\Pages;

use App\Modules\Rental\Filament\Resources\CatalogueCategories\CatalogueCategoryResource;
use App\Modules\Rental\Filament\Support\SyncsBilingualTranslations;
use Filament\Resources\Pages\CreateRecord;

class CreateCatalogueCategory extends CreateRecord
{
    use SyncsBilingualTranslations;

    protected static string $resource = CatalogueCategoryResource::class;

    /**
     * @var array<string, array<string, mixed>>
     */
    private array $pendingTranslations = [];

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $this->pendingTranslations = $this->extractTranslationsData($data);

        return $data;
    }

    protected function afterCreate(): void
    {
        $this->syncTranslations($this->record, $this->pendingTranslations);
    }
}
