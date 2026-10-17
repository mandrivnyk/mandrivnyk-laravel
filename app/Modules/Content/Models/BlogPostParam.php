<?php

namespace App\Modules\Content\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * docs/tasks/P-328-the-post-pairs-are-in-the-data-now.md. One key of one post, as legacy
 * `blog_post_params` has it. Keyed by (`blog_post_id`, `name`): legacy has no id of its own here.
 */
#[Fillable(['blog_post_id', 'name', 'value'])]
class BlogPostParam extends Model
{
    /** The address of the same post in Ukrainian / in Russian. */
    public const HREFLANG_UK = 'seo_hreflang_uk';

    public const HREFLANG_RU = 'seo_hreflang_ru';

    /** Every key legacy is known to write; any other is carried too and reported. */
    public const KNOWN_NAMES = [
        self::HREFLANG_UK, self::HREFLANG_RU, 'seo_category_url', 'seo_category_title', 'seo_product_ids',
    ];

    public function post(): BelongsTo
    {
        return $this->belongsTo(BlogPost::class, 'blog_post_id');
    }
}
