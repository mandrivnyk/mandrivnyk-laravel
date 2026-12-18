<?php

namespace App\Modules\Rental\Filament\Resources\BoardGroups\Pages;

use App\Modules\Rental\Filament\Resources\BoardGroups\BoardGroupResource;
use App\Modules\Rental\Models\BoardGroup;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Contracts\Support\Htmlable;

class CreateBoardGroup extends CreateRecord
{
    protected static string $resource = BoardGroupResource::class;

    /** P-115: see EditBoardGroup::getTitle(). */
    public function getTitle(): string|Htmlable
    {
        return __('Створити вкладку дошки');
    }

    /** P-111: the number is not typed; a new tab goes last (before "Все інше"), and is dragged from there. */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data['sort'] = min(65535, ((int) BoardGroup::query()->max('sort')) + 1);

        return $data;
    }
}
