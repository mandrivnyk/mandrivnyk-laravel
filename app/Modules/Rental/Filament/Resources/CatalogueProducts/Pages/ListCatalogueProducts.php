<?php

namespace App\Modules\Rental\Filament\Resources\CatalogueProducts\Pages;

use App\Modules\Rental\Catalogue\CatalogueJournal;
use App\Modules\Rental\Catalogue\LanguageReadiness;
use App\Modules\Rental\Filament\Resources\CatalogueProducts\CatalogueProductResource;
use App\Modules\Rental\Models\CatalogueEvent;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;

class ListCatalogueProducts extends ListRecords
{
    protected static string $resource = CatalogueProductResource::class;

    protected function getHeaderActions(): array
    {
        return [
            // P-279: the journal of the whole list, with the names: a deleted one has no row to open.
            Action::make('journal')->label(fn () => __('Журнал'))->icon(Heroicon::OutlinedClipboardDocumentList)->color('gray')
                ->modalHeading(__('Журнал: товари'))
                ->modalContent(fn () => view('filament.rental.catalogue.journal', ['journal' => CatalogueJournal::recent(CatalogueEvent::PRODUCT)]))
                ->modalSubmitAction(false)
                ->modalCancelActionLabel(__('Закрити')),
            // P-302: the language gaps as numbers; the per-row lacks are the "Готовність" column.
            Action::make('languageReadiness')->label(fn () => __('Мовна готовність'))->icon(Heroicon::OutlinedLanguage)->color('gray')
                ->modalHeading(__('Мовна готовність каталогу'))
                ->modalContent(fn () => view('filament.rental.catalogue.language-readiness', ['report' => LanguageReadiness::report()]))
                ->modalSubmitAction(false)
                ->modalCancelActionLabel(__('Закрити')),
            CreateAction::make(),
        ];
    }
}
