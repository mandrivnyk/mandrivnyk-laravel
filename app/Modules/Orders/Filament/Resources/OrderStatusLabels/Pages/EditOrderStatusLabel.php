<?php

namespace App\Modules\Orders\Filament\Resources\OrderStatusLabels\Pages;

use App\Modules\Orders\Exceptions\OrderStatusesAreFixed;
use App\Modules\Orders\Filament\Resources\OrderStatusLabels\OrderStatusLabelResource;
use Filament\Resources\Pages\EditRecord;

class EditOrderStatusLabel extends EditRecord
{
    protected static string $resource = OrderStatusLabelResource::class;

    public function getSubheading(): string
    {
        return OrderStatusesAreFixed::translated();
    }
}
