<?php

namespace App\Modules\Rental\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * P-194: one folded view of a collision. Written by {@see \App\Modules\Rental\Availability\LostDemand}
 * and nowhere else. Carries no data about the client.
 */
#[Fillable(['catalogue_product_id', 'date_from', 'date_to', 'asked', 'taken', 'capacity', 'shortfall', 'actor_id', 'outcome', 'first_seen_at', 'last_seen_at'])]
class RentalLostDemand extends Model
{
    protected $table = 'rental_lost_demand';

    protected function casts(): array
    {
        return ['date_from' => 'date', 'date_to' => 'date', 'first_seen_at' => 'datetime', 'last_seen_at' => 'datetime'];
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
