<?php

namespace App\Modules\Content\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * docs/tasks/P-313-the-blog-data.md. Personal data of the commenter lives here as legacy has it.
 */
#[Fillable([
    'legacy_id', 'blog_post_id', 'parent_id', 'status', 'body', 'posted_at', 'legacy_author_id',
    'author_name', 'author_email', 'author_site', 'auth_provider', 'ip',
])]
class BlogComment extends Model
{
    public function post(): BelongsTo
    {
        return $this->belongsTo(BlogPost::class, 'blog_post_id');
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }
}
