<?php

namespace App\Modules\Rental\Filament\Resources\BoardGroups\Pages;

use App\Modules\Rental\Filament\Resources\BoardGroups\BoardGroupResource;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;

class ListBoardGroups extends ListRecords
{
    protected static string $resource = BoardGroupResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('models')->label(fn () => __('Порядок моделей'))->icon(Heroicon::OutlinedArrowsUpDown)->color('gray')
                ->url(BoardGroupResource::getUrl('models')),
            CreateAction::make(),
        ];
    }
}
