<?php

namespace App\Modules\Rental\Models;

use App\Modules\Rental\Pricing\WeekendRule;

/**
 * Holds the shop settings row for the length of a request. Bound `scoped`
 * (AppServiceProvider), dropped whenever the row is saved or deleted.
 */
final class CurrentShopSetting
{
    private ?RentalShopSetting $row = null;

    private ?string $grid = null;

    private ?bool $weekend = null;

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

    /**
     * P-393: whether the weekend promo is on for the shop. A narrow read that never writes: with an
     * empty table `fetch()` would create the row, and a price quote must not do that. No row, or a
     * NULL, gives the constant of the rule - the promo is on.
     */
    public function weekendEnabled(): bool
    {
        if ($this->row !== null) {
            return (bool) $this->row->weekend_enabled;
        }

        return $this->weekend ??= (bool) (RentalShopSetting::query()->orderBy('id')->first(['weekend_enabled'])?->weekend_enabled ?? WeekendRule::ENABLED);
    }

    public function forget(): void
    {
        $this->row = null;
        $this->grid = null;
        $this->weekend = null;
    }
}
