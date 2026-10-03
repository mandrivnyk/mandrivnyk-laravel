<?php

namespace App\Modules\Rental\Models;

/**
 * Holds the shop settings row for the length of a request. Bound `scoped`
 * (AppServiceProvider), dropped whenever the row is saved or deleted.
 */
final class CurrentShopSetting
{
    private ?RentalShopSetting $row = null;

    public function get(): RentalShopSetting
    {
        return $this->row ??= RentalShopSetting::fetch();
    }

    public function forget(): void
    {
        $this->row = null;
    }
}
