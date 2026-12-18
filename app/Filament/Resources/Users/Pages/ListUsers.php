<?php

namespace App\Filament\Resources\Users\Pages;

use App\Filament\Resources\Users\UserResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\Support\Htmlable;

class ListUsers extends ListRecords
{
    protected static string $resource = UserResource::class;

    public function getSubheading(): string|Htmlable|null
    {
        return __(UserResource::NOT_DELETED);
    }

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label(fn () => __('Новий користувач'))];
    }
}
