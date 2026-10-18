<?php

namespace App\Modules\Delivery\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/** P-343: a working branch (not a postomat) of Nova Poshta, by the carrier's `Ref`, in the city `city_ref`. */
#[Fillable(['ref', 'city_ref', 'number', 'name', 'name_ru', 'address', 'address_ru', 'load_id'])]
class NovaPoshtaBranch extends Model {}
