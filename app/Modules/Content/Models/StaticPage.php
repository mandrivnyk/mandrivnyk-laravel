<?php

namespace App\Modules\Content\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * docs/tasks/P-308-the-static-pages-have-no-table.md. Status, order and time of a page;
 * the texts and the slug of each language live in `translations()`.
 */
#[Fillable(['legacy_id', 'is_published', 'in_info_strip', 'sort', 'ours_since', 'created_at', 'updated_at'])]
class StaticPage extends Model
{
    protected function casts(): array
    {
        return ['is_published' => 'boolean', 'in_info_strip' => 'boolean', 'ours_since' => 'datetime'];
    }

    public function translations(): HasMany
    {
        return $this->hasMany(StaticPageTranslation::class);
    }
}
