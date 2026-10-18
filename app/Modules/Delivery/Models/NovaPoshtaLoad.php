<?php

namespace App\Modules\Delivery\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/** P-343: one FINISHED load of the directory (a load that failed leaves no row). `finished_at` is when it was done. */
#[Fillable(['finished_at', 'cities', 'branches'])]
class NovaPoshtaLoad extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return ['finished_at' => 'datetime'];
    }
}
