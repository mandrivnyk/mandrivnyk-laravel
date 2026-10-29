<?php

namespace App\Modules\Content\Filament\Resources\StaticPages\Pages;

use App\Modules\Content\Filament\Resources\StaticPages\StaticPageResource;
use Filament\Resources\Pages\ListRecords;

class ListStaticPages extends ListRecords
{
    protected static string $resource = StaticPageResource::class;
}
