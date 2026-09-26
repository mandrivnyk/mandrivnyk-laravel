<?php

namespace App\Modules\Rental\Filament\Resources\CatalogueProducts\Pages;

use App\Modules\Rental\Deletion\DeletionGuard;
use App\Modules\Rental\Filament\Resources\CatalogueProducts\CatalogueProductResource;
use App\Modules\Rental\Filament\Support\SyncsBilingualTranslations;
use App\Modules\Rental\Filament\Support\SyncsTariffAndTiers;
use App\Modules\Rental\Models\CatalogueProduct;
use Filament\Actions\DeleteAction;
use Filament\Notifications\Notification;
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

    /**
     * docs/tasks/P-24-delete-guards.md: `fleet_units`, `occupancies` and
     * `rental_bookings` are RESTRICT (P-23 left them in place on purpose) —
     * without this, deleting a held product gives the 500 the card is
     * about, not a sentence. `before()` rather than overriding `->action()`
     * entirely: when the guard passes, Filament's own `DeleteAction` still
     * does the delete and its own success notification.
     */
    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make()
                ->before(function (CatalogueProduct $record, DeleteAction $action): void {
                    $check = DeletionGuard::forProduct($record);

                    if (! $check->isBlocked()) {
                        return;
                    }

                    Notification::make()
                        ->danger()
                        ->title('Неможливо видалити товар')
                        ->body($check->blockersSentence())
                        ->send();

                    $action->halt();
                }),
        ];
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        // P-18 (docs/tasks/P-18-variants-block.md): the read-only variants
        // block reads all of these off `$this->record` — eager-loading them
        // here, once, is what keeps the edit screen's query count constant
        // regardless of how many variants or images a product has (up to
        // seventeen new variants on the real data). See
        // `VariantsBlockPresenter`'s own docblock.
        $this->record->loadMissing([
            'translations', 'tariff.tiers', 'images',
            'variants.translations', 'variants.supplierStocks.supplier', 'variants.images',
        ]);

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
