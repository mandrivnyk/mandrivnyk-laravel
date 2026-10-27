<?php

namespace App\Modules\Suppliers\Filament\Components;

use Filament\Forms\Components\Concerns\HasOptions;
use Filament\Forms\Components\Field;

/**
 * P-520: the legacy's `<select multiple size="10">` - a plain browser list with several rows on view, which is what
 * its two brand lists are. Filament's own multiple Select is a drop-down of chips (it is never native when it is
 * multiple), and a drop-down is not a list you move things between.
 */
class NativeMultiSelect extends Field
{
    use HasOptions;

    protected string $view = 'filament.suppliers.native-multiselect';

    protected int $rows = 10;

    public function rows(int $rows): static
    {
        $this->rows = $rows;

        return $this;
    }

    public function getRows(): int
    {
        return $this->rows;
    }
}
