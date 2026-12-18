<?php

namespace App\Modules\Suppliers\Filament\Resources\StockSyncSuppliers\Pages;

use App\Modules\Suppliers\Filament\Resources\StockSyncSuppliers\StockSyncSupplierResource;
use App\Modules\Suppliers\Journal\StockSyncSupplierJournal;
use App\Modules\Suppliers\Profile\CatalogueBrands;
use App\Modules\Suppliers\Profile\SupplierProfileForm;
use Filament\Resources\Pages\CreateRecord;

/**
 * P-520: "Новий постачальник" - the legacy's blank profile ({@see SupplierProfileForm::defaults()}: enabled, source
 * "upload", the four switches OFF), saved through the same rules as the edit page.
 */
class CreateStockSyncSupplier extends CreateRecord
{
    use ProbesTheSupplierSource;

    protected static string $resource = StockSyncSupplierResource::class;

    protected function fillForm(): void
    {
        $this->form->fill(SupplierProfileForm::state(null, CatalogueBrands::all()));
    }

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        return SupplierProfileForm::attributes($data, null);
    }

    /** P-523: credentials typed on the new profile are entered, too: the fields that differ from a blank profile. */
    protected function afterCreate(): void
    {
        $record = $this->getRecord();
        $blank = SupplierProfileForm::defaults();
        StockSyncSupplierJournal::replaced(
            auth()->user(), $record->code,
            StockSyncSupplierJournal::touched($record, $blank, $record->auth_password !== null),
        );
    }

    /** The legacy saves a new profile and probes it in one go: here the profile is created, and the answer follows to its page. */
    public function probeSource(): void
    {
        $this->create();
        if ($this->record !== null) {
            session()->flash('supplier-probe-result', $this->probeStored($this->record));
        }
    }

    /** The legacy's own sentence after "Зберегти профіль". */
    protected function getCreatedNotificationTitle(): ?string
    {
        return __('Профіль збережено.');
    }

    protected function getFormActions(): array
    {
        return [
            $this->getCreateFormAction()->label(fn () => __('Зберегти профіль')),
        ];
    }

    protected function getRedirectUrl(): string
    {
        return StockSyncSupplierResource::getUrl('edit', ['record' => $this->record]);
    }
}
