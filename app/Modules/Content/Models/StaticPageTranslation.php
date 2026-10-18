<?php

namespace App\Modules\Content\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * docs/tasks/P-308-the-static-pages-have-no-table.md. One language of a page, with its own slug.
 */
#[Fillable(['static_page_id', 'locale', 'slug', 'name', 'title', 'description', 'content', 'legacy_id', 'created_at', 'updated_at'])]
class StaticPageTranslation extends Model
{
    public function page(): BelongsTo
    {
        return $this->belongsTo(StaticPage::class, 'static_page_id');
    }
}
