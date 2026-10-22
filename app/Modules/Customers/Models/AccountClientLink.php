<?php

namespace App\Modules\Customers\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** P-426: a row of `customer_account_client` read as a model, to ask which act made it. Written by the claim and the checkout through the relation. */
class AccountClientLink extends Model
{
    protected $table = 'customer_account_client';

    protected $guarded = [];

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }
}
