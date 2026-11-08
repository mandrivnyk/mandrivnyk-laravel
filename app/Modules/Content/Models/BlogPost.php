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
// P-638: `ours_since` is NOT fillable - it is set by OurBlogPosts::mark() and by nothing else, so that no
// form and no importer can hand a post back to the legacy by accident.
class BlogPost extends Model
{
    protected function casts(): array
    {
        // P-638 casts `ours_since` and deliberately leaves `published_at` a string: eight readers on the
        // storefront already parse it themselves, and changing its type for one form would reach all of them.
        return ['comments_allowed' => 'boolean', 'ours_since' => 'datetime'];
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
