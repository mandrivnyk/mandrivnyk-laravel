<?php

namespace App\Modules\Rental\Models;

/**
 * Holds the shop settings row for the length of a request. Bound `scoped`
 * (AppServiceProvider), dropped whenever the row is saved or deleted.
 */
final class CurrentShopSetting
{
    private ?RentalShopSetting $row = null;

    private ?string $grid = null;

    public function get(): RentalShopSetting
    {
        return $this->row ??= RentalShopSetting::fetch();
    }

    /**
     * P-286: the one word the layout of every admin page asks for. When the whole row is already held it is read from
     * it; otherwise one narrow query (a column, not the row with its translations: two queries on every page for a word).
     */
    public function listGrid(): string
    {
        if ($this->row !== null) {
            return (string) $this->row->list_grid;
        }

        return $this->grid ??= (string) RentalShopSetting::query()->orderBy('id')->value('list_grid');
    }

    public function forget(): void
    {
        $this->row = null;
        $this->grid = null;
    }
}
