<?php

namespace App\Modules\Customers\Models;

use App\Modules\Customers\Enums\ClientSource;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * docs/architecture/clients-schema.md, "clients" (P-54).
 *
 * No orders relation: `orders.customer_id` has no foreign key yet.
 */
#[Fillable([
    'name', 'phone', 'phone_key', 'city', 'street', 'region', 'zip', 'country',
    'np_branch', 'source_site', 'comment',
])]
class Client extends Model
{
    protected function casts(): array
    {
        return [
            'source_site' => ClientSource::class,
        ];
    }

    public function legacyLinks(): HasMany
    {
        return $this->hasMany(ClientLegacyLink::class);
    }
}
