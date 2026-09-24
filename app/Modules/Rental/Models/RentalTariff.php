<?php

namespace App\Modules\Rental\Models;

use App\Modules\Rental\Enums\WeekendMode;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * docs/architecture/rental-schema.md, "Тариф".
 *
 * `tier_count` is the step boundary used to build
 * App\Modules\Rental\Pricing\Tariff; it is stored explicitly and is not
 * derived from the count of `tiers()` rows — see that class's docblock and
 * `rental_tariff_tiers`'s migration for why.
 */
#[Fillable(['catalogue_product_id', 'currency', 'price_next', 'tier_count', 'weekend_mode', 'legacy_id'])]
class RentalTariff extends Model
{
    protected function casts(): array
    {
        return [
            'price_next' => 'decimal:2',
            'weekend_mode' => WeekendMode::class,
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(CatalogueProduct::class, 'catalogue_product_id');
    }

    public function tiers(): HasMany
    {
        return $this->hasMany(RentalTariffTier::class, 'tariff_id');
    }
}
