<?php

namespace App\Modules\Rental\Filament\Resources\RentalCategories\Pages;

use App\Modules\Rental\Filament\Resources\RentalCategories\RentalCategoryResource;
use App\Modules\Rental\Filament\Support\SyncsBilingualTranslations;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditRentalCategory extends EditRecord
{
    use SyncsBilingualTranslations;

    protected static string $resource = RentalCategoryResource::class;

    /**
     * @var array<string, array<string, mixed>>
     */
    private array $pendingTranslations = [];

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(),
        ];
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        // Loaded once here, not in mount(), so `refreshFormData()` (used by
        // some Filament actions to re-hydrate) sees the same translations.
        $this->record->loadMissing('translations');

        return [
            ...$data,
            'translations' => $this->translationsForFill($this->record),
        ];
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $this->pendingTranslations = $this->extractTranslationsData($data);

        return $data;
    }

    protected function afterSave(): void
    {
        $this->syncTranslations($this->record, $this->pendingTranslations);
    }
}
