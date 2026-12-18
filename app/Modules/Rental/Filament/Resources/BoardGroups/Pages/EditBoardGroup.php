<?php

namespace App\Modules\Rental\Filament\Resources\BoardGroups\Pages;

use App\Modules\Rental\Filament\Resources\BoardGroups\BoardGroupResource;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Contracts\Support\Htmlable;

class EditBoardGroup extends EditRecord
{
    protected static string $resource = BoardGroupResource::class;

    /** P-115: Filament title-cases the model label ("Змінити Вкладка Дошки"); the accusative is spelled out, as P-113 did for categories. */
    public function getTitle(): string|Htmlable
    {
        return __('Змінити вкладку дошки');
    }

    /** Deleting a group only moves its categories to "Все інше": no product or category is touched. */
    protected function getHeaderActions(): array
    {
        return [DeleteAction::make()];
    }
}
