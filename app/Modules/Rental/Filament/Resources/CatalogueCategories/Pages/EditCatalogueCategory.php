<?php

namespace App\Modules\Rental\Filament\Resources\CatalogueCategories\Pages;

use App\Modules\Rental\Catalogue\CatalogueJournal;
use App\Modules\Rental\Deletion\DeletionGuard;
use App\Modules\Rental\Filament\Resources\CatalogueCategories\CatalogueCategoryResource;
use App\Modules\Rental\Filament\Support\JournalsCatalogueChanges;
use App\Modules\Rental\Filament\Support\ManagesCategoryImage;
use App\Modules\Rental\Filament\Support\SyncsTranslations;
use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueEvent;
use Filament\Actions\DeleteAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;

class EditCatalogueCategory extends EditRecord
{
    use JournalsCatalogueChanges;
    use ManagesCategoryImage;
    use SyncsTranslations;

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

    /**
     * P-113: the name of the category, so the page says which one it is;
     * `getRecordTitle()` of the resource is the same name.
     */
    public function getTitle(): string|Htmlable
    {
        return CatalogueCategoryResource::getRecordTitle($this->getRecord());
    }

    /**
     * docs/tasks/P-24-delete-guards.md, "Категорія", updated by
     * docs/tasks/P-27-category-children.md: `catalogue_products.catalogue_category_id`
     * and, since P-27, `catalogue_categories.parent_id` are both RESTRICT
     * (block — `before()`); only `catalogue_category_product` is CASCADE
     * (would happen silently — named in `modalDescription()` so the
     * manager sees it *before* confirming, not after).
     */
    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make()
                ->modalHeading(__('Видалити категорію'))
                ->modalDescription(fn (CatalogueCategory $record): ?string => static::deletionModalDescription($record))
                ->before(function (CatalogueCategory $record, DeleteAction $action): void {
                    $this->deletedTitle = CatalogueCategoryResource::categoryLabel($record->loadMissing('translations'));
                    $check = DeletionGuard::forCategory($record);

                    if (! $check->isBlocked()) {
                        return;
                    }

                    Notification::make()
                        ->danger()
                        ->title(__('Неможливо видалити категорію'))
                        ->body($check->blockersSentence())
                        ->send();

                    $action->halt();
                })
                ->after(fn (CatalogueCategory $record) => CatalogueJournal::deleted(auth()->user(), CatalogueEvent::CATEGORY, $record->id, $this->deletedTitle)),
        ];
    }

    /**
     * `public` rather than `protected` so it can be asserted directly in
     * tests — same reasoning as `CatalogueCategoryResource::categoryLabel()`.
     * Filament's action modals load their content lazily (`wire:partial`),
     * so `Livewire::test()->mountAction('delete')->assertSee(...)` cannot
     * see this text without simulating the browser's own follow-up
     * request; calling the exact function `modalDescription()` is wired to
     * is the direct, framework-independent way to assert its output.
     */
    public static function deletionModalDescription(CatalogueCategory $category): ?string
    {
        $check = DeletionGuard::forCategory($category);

        if ($check->isBlocked()) {
            return __('Видалення буде заблоковано.').' '.$check->blockersSentence();
        }

        $warnings = $check->warningsSentence();

        if ($warnings === null) {
            // Nothing follows this delete: no product links to cut, no
            // children to reparent. Filament's own confirmation text says
            // enough, and claiming consequences that do not exist is what
            // P-24's review caught (18 of the 28 deletable categories).
            return null;
        }

        return __('Категорію буде видалено без блокування, але це не безслідно: :warnings', ['warnings' => $warnings]);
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
        $this->journalTakeBefore();
        $this->pendingTranslations = $this->extractTranslationsData($data);

        return $data;
    }

    protected function afterSave(): void
    {
        $this->syncTranslations($this->record, $this->pendingTranslations);
        $this->journalWriteChanges();
    }

    private string $deletedTitle = '';

    protected function journalSubject(): string
    {
        return CatalogueEvent::CATEGORY;
    }

    protected function journalSnapshot(Model $record): array
    {
        return CatalogueJournal::categorySnapshot($record->id, $this->journalColumns());
    }

    protected function journalTitle(Model $record): string
    {
        return CatalogueCategoryResource::categoryLabel($record->loadMissing('translations'));
    }
}
