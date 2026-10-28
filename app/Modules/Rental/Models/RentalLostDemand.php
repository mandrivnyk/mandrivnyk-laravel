<?php

namespace App\Modules\Rental\Models;

use App\Models\User;
use App\Modules\Rental\Availability\LostDemand;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * P-194: one press of "write this down as lost demand". Written by {@see LostDemand}
 * and nowhere else. Carries no data about the client. asked/taken/capacity/shortfall are what the
 * manager saw, not what was occupied.
 */
#[Fillable(['catalogue_product_id', 'date_from', 'date_to', 'asked', 'taken', 'capacity', 'shortfall', 'actor_id'])]
class RentalLostDemand extends Model
{
    protected $table = 'rental_lost_demand';

    protected function casts(): array
    {
        return ['date_from' => 'date', 'date_to' => 'date'];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(CatalogueProduct::class, 'catalogue_product_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
