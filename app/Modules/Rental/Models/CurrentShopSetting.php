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

    private bool $markRead = false;

    private ?string $mark = null;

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

    /**
     * P-548: the path of the header's mark, NULL = our vector. A narrow read that never writes (the header is on every
     * GET; `fetch()` would create a row and load the translations).
     */
    public function brandMark(): ?string
    {
        if ($this->row !== null) {
            return $this->row->brand_mark ?: null;
        }
        if (! $this->markRead) {
            $this->mark = RentalShopSetting::query()->orderBy('id')->value('brand_mark') ?: null;
            $this->markRead = true;
        }

        return $this->mark;
    }

    /**
     * P-549: the lines of the header's terms in one locale, the empty ones left out (an empty line leaves no place). Read from
     * the row this request already holds: the header asks for the shop's phone in the same breath, which loads the row with its
     * translations ({@see get()}), so the terms cost no query of their own. Nothing typed in this locale: nothing is said, never the
     * other language.
     *
     * @return list<string>
     */
    public function terms(string $locale): array
    {
        $row = $this->get();

        return array_values(array_filter(array_map(fn (string $term) => $row->termIn($locale, $term), RentalShopSetting::TERMS)));
    }

    public function forget(): void
    {
        $this->markRead = false;
        $this->mark = null;
        $this->row = null;
        $this->grid = null;
        $this->weekend = null;
    }
}
