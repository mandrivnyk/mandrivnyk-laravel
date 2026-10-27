<?php

namespace App\Modules\Suppliers\Filament\Resources\StockSyncSuppliers\Pages;

use App\Modules\Suppliers\Filament\Resources\StockSyncSuppliers\StockSyncSupplierResource;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;

/**
 * P-516: saving maps the two write-only fields onto their columns ONLY when something was typed (an empty field
 * means "leave it", not "erase"); erasing is its own action with a confirmation.
 */
class EditStockSyncSupplier extends EditRecord
{
    protected static string $resource = StockSyncSupplierResource::class;

    /**
     * Filament pours EVERY attribute of the record into the form state, field or not, and the state travels to the
     * browser in the page's snapshot. `$hidden` drops the password already; `auth_extra` is not hidden, so it goes here.
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        unset($data['auth_password'], $data['auth_extra']);

        return $data;
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $password = $data['new_password'] ?? null;
        $extra = $data['new_extra'] ?? null;
        unset($data['new_password'], $data['new_extra']);

        if (filled($password)) {
            $data['auth_password'] = $password;
        }
        if (filled($extra)) {
            $data['auth_extra'] = json_decode((string) $extra, true);
        }

        return $data;
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('eraseSecrets')
                ->label('Стерти пароль і додаткові параметри')
                ->color('danger')
                ->requiresConfirmation()
                ->modalDescription('Збережений пароль і додаткові параметри входу буде видалено. Логін і адреса лишаться. Порожнє поле пароля у формі цього не робить: стирання тільки тут.')
                ->action(function (): void {
                    $this->getRecord()->forceFill(['auth_password' => null, 'auth_extra' => null])->save();
                    $this->refreshFormData(['new_password', 'new_extra']);
                    Notification::make()->title('Пароль стерто')->success()->send();
                }),
        ];
    }
}
