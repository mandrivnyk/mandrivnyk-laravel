<?php

namespace App\Modules\Suppliers\Filament\Resources\StockSyncSuppliers\Pages;

use App\Modules\Suppliers\Etl\LegacySupplierPresetRepository;
use App\Modules\Suppliers\Etl\SupplierPresetImport;
use App\Modules\Suppliers\Filament\Resources\StockSyncSuppliers\StockSyncSupplierResource;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Throwable;

class ListStockSyncSuppliers extends ListRecords
{
    protected static string $resource = StockSyncSupplierResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('runs')->label(fn () => __('Прогони'))->color('gray')->url(StockSyncSupplierResource::getUrl('runs')),
            CreateAction::make()->label(fn () => __('Новий постачальник')),
            Action::make('installPresets')->label(fn () => __('Додати стартові профілі'))->color('gray')
                ->action(fn () => $this->installPresets()),
        ];
    }

    /**
     * The legacy's `InstallPresets`: adds the starting profiles that are not there yet and touches none that is.
     * The source is P-514's (`suppliers:presets:import`, the legacy's own table without its credentials), not the
     * legacy's code constant - see the report of P-520 for why that is a fork and not a copy.
     */
    public function installPresets(): void
    {
        try {
            $rows = app(LegacySupplierPresetRepository::class)->presets();
        } catch (Throwable) {
            // The driver's own message is not shown: it may name the host and the user of the other database.
            Notification::make()->title(__('Легасі-база не відповідає, стартові профілі взяти нізвідки.'))->danger()->send();

            return;
        }

        $added = count(SupplierPresetImport::run($rows, apply: true)['create']);
        Notification::make()
            ->title($added > 0 ? __('Додано стартових профілів: :count', ['count' => $added]) : __('Усі стартові профілі вже є.'))
            ->success()
            ->send();
    }
}
