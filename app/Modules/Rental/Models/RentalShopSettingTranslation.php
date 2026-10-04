<?php

namespace App\Modules\Rental\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * docs/tasks/P-108-settings-two-languages.md: the shop name in one locale.
 * Same shape as the catalogue translations; a locale without a row is a name
 * nobody has typed yet.
 */
#[Fillable(['rental_shop_setting_id', 'locale', 'name'])]
class RentalShopSettingTranslation extends Model
{
    public function setting(): BelongsTo
    {
        return $this->belongsTo(RentalShopSetting::class, 'rental_shop_setting_id');
    }
}
