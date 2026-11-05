<?php

namespace App\Modules\Content\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * docs/tasks/P-313-the-blog-data.md. The language of a post is the language of its blog.
 */
#[Fillable([
    'legacy_id', 'blog_id', 'slug', 'title', 'featured_image', 'status', 'published_at', 'body', 'body_before_cut', 'cut_link_label',
    'comments_allowed', 'meta_title', 'meta_keywords', 'meta_description', 'legacy_author_id', 'author_name',
])]
class BlogPost extends Model
{
    protected function casts(): array
    {
        return ['comments_allowed' => 'boolean'];
    }

    public function blog(): BelongsTo
    {
        return $this->belongsTo(Blog::class);
    }

    public function comments(): HasMany
    {
        return $this->hasMany(BlogComment::class);
    }

    public function params(): HasMany
    {
        return $this->hasMany(BlogPostParam::class);
    }
}
