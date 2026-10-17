<?php

namespace App\Modules\Content\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * docs/tasks/P-313-the-blog-data.md. A blog has ONE language; it is not a translation of
 * another blog.
 */
#[Fillable(['legacy_id', 'locale', 'slug', 'name', 'status', 'sort'])]
class Blog extends Model
{
    public function posts(): HasMany
    {
        return $this->hasMany(BlogPost::class);
    }
}
