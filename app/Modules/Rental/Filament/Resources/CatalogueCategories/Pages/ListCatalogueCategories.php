<?php

namespace App\Modules\Rental\Filament\Resources\CatalogueCategories\Pages;

use App\Modules\Rental\Catalogue\CatalogueJournal;
use App\Modules\Rental\Filament\Resources\CatalogueCategories\CatalogueCategoryResource;
use App\Modules\Rental\Models\CatalogueEvent;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;

class ListCatalogueCategories extends ListRecords
{
    protected static string $resource = CatalogueCategoryResource::class;

    protected function getHeaderActions(): array
    {
        return [
            // P-279: the journal of the whole list, with the names: a deleted one has no row to open.
            Action::make('journal')->label(fn () => __('Журнал'))->icon(Heroicon::OutlinedClipboardDocumentList)->color('gray')
                ->modalHeading(__('Журнал: категорії'))
                ->modalContent(fn () => view('filament.rental.catalogue.journal', ['journal' => CatalogueJournal::recent(CatalogueEvent::CATEGORY)]))
                ->modalSubmitAction(false)
                ->modalCancelActionLabel(__('Закрити')),
            CreateAction::make()->label(fn () => __('Створити категорію')),
        ];
    }
}
