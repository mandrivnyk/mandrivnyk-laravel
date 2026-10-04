<?php

namespace App\Modules\Rental\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * P-109: a tab of the occupancy board. A view, not a level of the catalogue: it names categories and
 * never changes the category of a product. Read only by `OccupancyGrid` and edited only by
 * `BoardGroupResource`; reading it anywhere else would make it a second category tree.
 */
#[Fillable(['name', 'sort'])]
class BoardGroup extends Model
{
    public function categories(): BelongsToMany
    {
        return $this->belongsToMany(CatalogueCategory::class, 'board_group_categories', 'board_group_id', 'catalogue_category_id');
    }
}
