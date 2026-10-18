<?php

namespace App\Modules\Delivery\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/** P-343: a city that has a working branch of Nova Poshta, by the carrier's `Ref`. */
#[Fillable(['ref', 'name', 'name_ru', 'area', 'load_id'])]
class NovaPoshtaCity extends Model {}
