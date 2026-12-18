<?php

namespace App\Modules\Suppliers\Filament\Resources\StockSyncSuppliers\Pages;

use App\Modules\Suppliers\Filament\Resources\StockSyncSuppliers\StockSyncSupplierResource;
use App\Modules\Suppliers\Journal\StockSyncSupplierJournal;
use App\Modules\Suppliers\PriceList\Source\SavedPriceFile;
use App\Modules\Suppliers\Profile\CatalogueBrands;
use App\Modules\Suppliers\Profile\SupplierProfileForm;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;

/**
 * P-516 + P-520: the profile form. Three rules from P-516 stay: the state is built BY NAME (nothing of the record
 * that the form does not name reaches the page); a typed password replaces the stored one and an empty field
 * leaves it; and erasing is a separate action with a confirmation.
 */
class EditStockSyncSupplier extends EditRecord
{
    use ProbesTheSupplierSource;

    protected static string $resource = StockSyncSupplierResource::class;

    public function mount(int|string $record): void
    {
        parent::mount($record);

        // A probe that was started on the create page ends here: the profile had to exist before it could be tested.
        $this->probeResult = session()->pull('supplier-probe-result');
    }

    /**
     * Filament pours EVERY attribute of the record into the form state, field or not, and the state travels to the
     * browser in the page's snapshot (`wire:snapshot`). P-516 measured it: `auth_extra` arrived as clear text. So the
     * state is not poured but built: {@see SupplierProfileForm::state()} names every key it returns.
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        return SupplierProfileForm::state($this->getRecord(), CatalogueBrands::all());
    }

    /** What the credentials were before the save: the journal (P-523) compares them and keeps only the field NAMES. */
    private array $credentialsBefore = [];

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $record = $this->getRecord();
        $this->credentialsBefore = [
            'auth_login' => $record->auth_login, 'auth_url' => $record->auth_url, 'auth_extra' => $record->auth_extra,
        ];

        return SupplierProfileForm::attributes($data, $this->getRecord());
    }

    /** What was typed into the password field has been stored; it must not stay in the page's state. */
    protected function afterSave(): void
    {
        $record = $this->getRecord();
        StockSyncSupplierJournal::replaced(
            auth()->user(), $record->code,
            StockSyncSupplierJournal::touched($record, $this->credentialsBefore, $record->wasChanged('auth_password')),
        );
        $this->data['new_password'] = null;
    }

    public function probeSource(): void
    {
        $this->save(shouldRedirect: false, shouldSendSavedNotification: false);
        $this->probeResult = $this->probeStored($this->getRecord());
    }

    /** The legacy's own sentence after "Зберегти профіль". */
    protected function getSavedNotificationTitle(): ?string
    {
        return __('Профіль збережено.');
    }

    protected function getFormActions(): array
    {
        return [
            $this->getSaveFormAction()->label(fn () => __('Зберегти профіль')),
            Action::make('probeSource')->label(fn () => __('Перевірити джерело'))->color('gray')
                ->action(fn () => $this->probeSource()),
            Action::make('deleteProfile')->label(fn () => __('Видалити'))->color('danger')
                ->visible(fn (): bool => StockSyncSupplierResource::canDelete($this->getRecord()))
                ->requiresConfirmation()
                ->modalHeading(fn (): string => __('Видалити профіль «:name»?', ['name' => $this->getRecord()->name]))
                // P-535: the runs go, the line about the credentials stays; the old "with its journal" promised both gone.
                ->modalDescription(__('Разом із профілем зникнуть журнал його прогонів синхронізації та збережений файл прайсу. Запис у журналі доступів лишиться: у ньому буде код профілю, хто й коли його видалив.'))
                ->action(function (): void {
                    $profile = $this->getRecord();
                    StockSyncSupplierJournal::deleted(auth()->user(), $profile->code, StockSyncSupplierJournal::held($profile));
                    // The runs and their rows go with it (foreign keys cascade); the kept price file is a file, so by hand.
                    SavedPriceFile::forget($profile);
                    $profile->delete();
                    Notification::make()->title(__('Профіль видалено.'))->success()->send();
                    $this->redirect(StockSyncSupplierResource::getUrl('index'));
                }),
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('eraseSecrets')
                ->label(fn () => __('Стерти пароль'))
                ->color('danger')
                ->requiresConfirmation()
                ->modalDescription(__('Збережений пароль буде видалено. Логін і адреса лишаться. Порожнє поле пароля у формі цього не робить: стирання тільки тут.'))
                ->action(function (): void {
                    $record = $this->getRecord();
                    $had = $record->auth_password !== null;
                    $record->forceFill(['auth_password' => null])->save();
                    if ($had) {
                        StockSyncSupplierJournal::erased(auth()->user(), $record->code);
                    }
                    $this->refreshFormData(['new_password']);
                    Notification::make()->title(__('Пароль стерто'))->success()->send();
                }),
        ];
    }
}
