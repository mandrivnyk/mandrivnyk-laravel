<?php

namespace App\Modules\Rental\Filament\Resources\CatalogueProducts\Pages;

use App\Modules\Rental\Filament\Resources\CatalogueProducts\CatalogueProductResource;
use App\Modules\Rental\Filament\Support\SyncsBilingualTranslations;
use App\Modules\Rental\Filament\Support\SyncsTariffAndTiers;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditCatalogueProduct extends EditRecord
{
    use SyncsBilingualTranslations;
    use SyncsTariffAndTiers;

    protected static string $resource = CatalogueProductResource::class;

    /**
     * @var array<string, array<string, mixed>>
     */
    private array $pendingTranslations = [];

    /**
     * @var array<string, mixed>
     */
    private array $pendingTariff = [];

    /**
     * @var array<int|string, mixed>
     */
    private array $pendingTariffTiers = [];

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(),
        ];
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $this->record->loadMissing(['translations', 'tariff.tiers']);

        return [
            ...$data,
            'translations' => $this->translationsForFill($this->record),
            ...$this->tariffForFill($this->record),
        ];
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $this->pendingTranslations = $this->extractTranslationsData($data);
        $this->pendingTariff = $this->extractTariffData($data);
        $this->pendingTariffTiers = $this->extractTariffTiersData($data);

        return $data;
    }

    protected function afterSave(): void
    {
        $this->syncTranslations($this->record, $this->pendingTranslations);
        $this->syncTariff($this->record, $this->pendingTariff, $this->pendingTariffTiers);
    }

    /**
     * Products carry `extra_info` on top of the fields categories have —
     * docs/architecture/rental-schema.md, "Каталог".
     */
    protected function translationFields(): array
    {
        return ['name', 'summary', 'description', 'extra_info', 'seo_title', 'seo_description'];
    }
}
