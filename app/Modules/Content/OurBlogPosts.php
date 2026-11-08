<?php

namespace App\Modules\Content;

use App\Modules\Content\Etl\BlogImporter;
use App\Modules\Content\Etl\BlogReconciler;
use App\Modules\Content\Models\BlogPost;
use Illuminate\Support\Facades\DB;

/**
 * P-638: THE place that names which posts of the blog are ours - the twin of {@see OurPages} for P-550, and
 * for the same reason.
 *
 * A post a person has edited in the admin has `blog_posts.ours_since` set; from then on the legacy no longer
 * owns its words. The two readers of the legacy ask this place and nowhere else:
 *
 * - {@see BlogImporter} does not write such a post, and does not prune it either;
 * - {@see BlogReconciler} does not compare its text with the legacy, and SAYS how many posts that is, so
 *   that a green reconciliation cannot be silent about what it did not look at.
 *
 * The mark is set once, at the first edit, and is never cleared by the application: giving a post back to
 * the legacy would be a decision, and nothing here makes it.
 */
final class OurBlogPosts
{
    /** @return list<int> `blog_posts.id` of the posts that are ours */
    public static function ids(): array
    {
        return DB::table('blog_posts')->whereNotNull('ours_since')->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * Legacy ids of the posts that are ours, as the importer keys its posts by them. A hand-made post (no
     * legacy id) is not in the list: nobody compares it with the legacy anyway.
     *
     * @return list<int>
     */
    public static function legacyIds(): array
    {
        return DB::table('blog_posts')->whereNotNull('ours_since')->whereNotNull('legacy_id')->orderBy('legacy_id')->pluck('legacy_id')->map(fn ($id) => (int) $id)->all();
    }

    /** Marks the post as ours, at the moment of the first edit; a later edit leaves the moment where it was. */
    public static function mark(BlogPost $post): void
    {
        if ($post->ours_since === null) {
            $post->forceFill(['ours_since' => now()])->save();
        }
    }
}
