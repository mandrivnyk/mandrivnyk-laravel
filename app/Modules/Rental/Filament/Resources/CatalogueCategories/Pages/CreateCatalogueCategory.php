<?php

namespace App\Modules\Rental\Filament\Resources\CatalogueCategories\Pages;

use App\Modules\Rental\Filament\Resources\CatalogueCategories\CatalogueCategoryResource;
use App\Modules\Rental\Catalogue\CatalogueJournal;
use App\Modules\Rental\Filament\Support\JournalsCatalogueChanges;
use App\Modules\Rental\Filament\Support\SyncsBilingualTranslations;
use App\Modules\Rental\Models\CatalogueEvent;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;

class CreateCatalogueCategory extends CreateRecord
{
    use JournalsCatalogueChanges;
    use SyncsBilingualTranslations;

    protected static string $resource = CatalogueCategoryResource::class;

    /**
     * @var array<string, array<string, mixed>>
     */
    private array $pendingTranslations = [];

    /**
     * @return array<int, string>
     */
    protected function translationFields(): array
    {
        return ['name', 'summary', 'description', 'seo_title', 'seo_description', 'seo_keywords'];
    }

    public function getTitle(): string|Htmlable
    {
        return 'Створити категорію';
    }

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $this->pendingTranslations = $this->extractTranslationsData($data);

        return $data;
    }

    protected function afterCreate(): void
    {
        $this->syncTranslations($this->record, $this->pendingTranslations);
        $this->journalWriteCreated();
    }

    protected function journalSubject(): string
    {
        return CatalogueEvent::CATEGORY;
    }

    protected function journalTitle(Model $record): string
    {
        return CatalogueCategoryResource::categoryLabel($record->loadMissing('translations'));
    }
}
