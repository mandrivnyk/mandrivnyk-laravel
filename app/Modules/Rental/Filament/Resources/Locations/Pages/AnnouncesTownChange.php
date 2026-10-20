<?php

namespace App\Modules\Rental\Filament\Resources\Locations\Pages;

use App\Modules\Rental\Settings\PickupPlace;
use App\Modules\Rental\Settings\TownInProse;

/**
 * P-396: reads the town of the pickup place (PickupPlace, the one source) before and after the page saves,
 * and tells the manager which texts name the town in words when it moved.
 */
trait AnnouncesTownChange
{
    private ?string $townBeforeSave = null;

    protected function beforeSave(): void
    {
        $this->townBeforeSave = PickupPlace::town();
    }

    protected function afterSave(): void
    {
        TownInProse::announceIfChanged($this->townBeforeSave, PickupPlace::town());
    }
}
