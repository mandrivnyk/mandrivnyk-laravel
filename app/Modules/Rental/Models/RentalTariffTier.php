<?php

namespace App\Modules\Rental\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * docs/architecture/rental-schema.md, "Тариф": stored sparsely — a day
 * with no configured price is not written as a row here.
 */
#[Fillable(['tariff_id', 'day', 'price'])]
class RentalTariffTier extends Model
{
    protected function casts(): array
    {
        return [
            'price' => 'decimal:2',
        ];
    }

    public function tariff(): BelongsTo
    {
        return $this->belongsTo(RentalTariff::class, 'tariff_id');
    }
}
