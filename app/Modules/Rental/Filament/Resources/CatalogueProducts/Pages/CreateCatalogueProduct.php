<?php

namespace App\Modules\Rental\Filament\Resources\CatalogueProducts\Pages;

use App\Modules\Rental\Catalogue\CatalogueJournal;
use App\Modules\Rental\Filament\Resources\CatalogueProducts\CatalogueProductResource;
use App\Modules\Rental\Filament\Support\JournalsCatalogueChanges;
use App\Modules\Rental\Filament\Support\KeepsCanonicalCategoryLinked;
use App\Modules\Rental\Filament\Support\SyncsBilingualTranslations;
use App\Modules\Rental\Filament\Support\SyncsExtraCategories;
use App\Modules\Rental\Filament\Support\SyncsTariffAndTiers;
use App\Modules\Rental\Models\CatalogueEvent;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateCatalogueProduct extends CreateRecord
{
    use JournalsCatalogueChanges;
    use KeepsCanonicalCategoryLinked;
    use SyncsBilingualTranslations;
    use SyncsExtraCategories;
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

    /**
     * `translations`, `tariff` and `tariff_tiers` are not columns on
     * `catalogue_products` — stripped here so `CatalogueProduct::create()` only
     * ever sees its own fillable attributes, then applied in `afterCreate()`
     * once the product has an id.
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $this->pendingTranslations = $this->extractTranslationsData($data);
        $this->pendingTariff = $this->extractTariffData($data);
        $this->pendingTariffTiers = $this->extractTariffTiersData($data);

        return $data;
    }

    protected function afterCreate(): void
    {
        $this->syncTranslations($this->record, $this->pendingTranslations);
        $this->syncExtraCategories($this->record, $this->chosenCategories());
        $this->syncTariff($this->record, $this->pendingTariff, $this->pendingTariffTiers);
        $this->journalWriteCreated();
    }

    protected function journalSubject(): string
    {
        return CatalogueEvent::PRODUCT;
    }

    protected function journalTitle(Model $record): string
    {
        return CatalogueJournal::productTitle($record);
    }

    /**
     * Products carry `extra_info` on top of the fields categories have —
     * docs/architecture/rental-schema.md, "Каталог".
     */
    protected function translationFields(): array
    {
        return ['name', 'summary', 'description', 'kit', 'extra_info', 'seo_title', 'seo_description'];
    }
}
