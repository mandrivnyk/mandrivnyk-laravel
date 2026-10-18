<?php

namespace App\Modules\Delivery\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/** P-343: one FINISHED load of the directory (a load that failed leaves no row). `finished_at` is when it was done. P-367: `pages_failed` > 0 is a PARTIAL load. */
#[Fillable(['finished_at', 'cities', 'branches', 'pages_failed', 'failed_pages', 'failed_why'])]
class NovaPoshtaLoad extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return ['finished_at' => 'datetime', 'pages_failed' => 'integer', 'failed_pages' => 'array', 'failed_why' => 'array'];
    }
}
