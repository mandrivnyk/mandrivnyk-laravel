<?php

namespace App\Modules\Content\Etl;

use App\Modules\Content\Models\Blog;
use App\Modules\Content\Models\BlogComment;
use App\Modules\Content\Models\BlogPost;
use App\Modules\Content\Models\BlogPostParam;
use App\Modules\Content\OurBlogPosts;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * `content:blog:import` — docs/tasks/P-313-the-blog-data.md.
 *
 * Legacy has two separate blogs, each with its own slug and posts; the language is a property
 * of the blog (`blog_blog.mylang_locale`), and a post that names a language of its own must
 * name its blog's. Nothing links a post of one blog to a post of the other, so none is made.
 *
 * Every value outside the known sets (blog locale, blog/post/comment status), a post whose
 * language contradicts its blog, a comment whose blog is not its post's blog, a reply whose
 * parent is missing or on another post: the run stops naming the legacy id; nothing is skipped.
 *
 * `blog_post_params` (P-328) come across whole, whatever the key: the keys legacy is known to write
 * ({@see BlogPostParam::KNOWN_NAMES}) and any other, which is carried too and reported by post id and
 * key (`paramsOutsideTheSet`) so that nobody has to guess it was skipped. A param whose post is not in
 * the source stops the run. The pair of a post is the two `seo_hreflang_*` keys, named in the data; the
 * importer makes none.
 *
 * Nothing is cleaned: titles, slugs, HTML and comment texts come across byte for byte, unpublished
 * posts and deleted comments too. Idempotent by `legacy_id`; rows with `legacy_id IS NULL` are
 * hand-made and never touched.
 *
 * P-638: and neither is a post a person has EDITED in the admin ({@see OurBlogPosts}). Until that card the
 * screen wrote only `featured_image`, which this importer happens not to name, so the picture survived by
 * omission; the editor writes the title, the body, the teaser, the SEO, the status, the date and the author,
 * every one of which is written below. Such a post is counted and skipped whole, and the count is printed -
 * a run that left posts alone must not read like one that wrote them.
 */
class BlogImporter
{
    private const LOCALES = ['ru_RU' => 'ru', 'uk_UA' => 'uk'];

    private const BLOG_STATUSES = ['public', 'private'];

    private const POST_STATUSES = ['draft', 'deadline', 'scheduled', 'published'];

    private const COMMENT_STATUSES = ['approved', 'deleted'];

    public function __construct(private readonly LegacyBlogSource $legacy) {}

    public function import(): BlogImportSummary
    {
        $summary = new BlogImportSummary;
        $blogs = $this->legacy->blogs()->keyBy(fn ($r) => (int) $r->id);
        $posts = $this->legacy->posts()->keyBy(fn ($r) => (int) $r->id);
        $comments = $this->legacy->comments()->keyBy(fn ($r) => (int) $r->id);
        $params = $this->legacy->postParams();

        $this->assertKnown($blogs, $posts, $comments, $params);

        DB::transaction(function () use ($blogs, $posts, $comments, $params, $summary) {
            $blogIds = [];
            foreach ($blogs as $id => $row) {
                $blog = Blog::firstOrNew(['legacy_id' => $id]);
                $blog->fill([
                    'locale' => self::LOCALES[$row->mylang_locale],
                    'slug' => $row->url,
                    'name' => $row->name,
                    'status' => $row->status,
                    'sort' => (int) $row->sort,
                ]);
                $this->save($blog, $summary, 'blogs');
                $summary->blogs++;
                $blogIds[$id] = $blog->id;
            }

            $postIds = [];
            $ours = OurBlogPosts::legacyIds();
            foreach ($posts as $id => $row) {
                $post = BlogPost::firstOrNew(['legacy_id' => $id]);
                if (in_array($id, $ours, true)) {
                    // P-638: edited in the admin, so the WORDS are ours - title, body, teaser, SEO, status,
                    // date, author. The post keeps its place in the tally and its id for the params and the
                    // comments below, which belong to legacy still; nothing of it is written here.
                    $summary->ours++;
                    $summary->posts++;
                    $summary->postsUnchanged++;
                    $postIds[$id] = $post->id;

                    continue;
                }
                $post->fill([
                    'blog_id' => $blogIds[(int) $row->blog_id],
                    'slug' => $row->url,
                    'title' => $row->title,
                    'status' => $row->status,
                    'published_at' => $row->datetime,
                    'body' => $row->text,
                    'body_before_cut' => $row->text_before_cut,
                    'cut_link_label' => $row->cut_link_label,
                    'comments_allowed' => (bool) $row->comments_allowed,
                    'meta_title' => $row->meta_title,
                    'meta_keywords' => $row->meta_keywords,
                    'meta_description' => $row->meta_description,
                    'legacy_author_id' => (int) $row->contact_id,
                    'author_name' => $row->contact_name,
                ]);
                $this->save($post, $summary, 'posts');
                $summary->posts++;
                $postIds[$id] = $post->id;
            }

            $kept = [];
            foreach ($params as $row) {
                $param = BlogPostParam::firstOrNew(['blog_post_id' => $postIds[(int) $row->post_id], 'name' => $row->name]);
                $param->fill(['value' => $row->value]);
                $this->save($param, $summary, 'params');
                $summary->params++;
                $kept[] = $param->id;
                in_array($row->name, BlogPostParam::KNOWN_NAMES, true) || $summary->paramsOutsideTheSet[] = "{$row->post_id}:{$row->name}";
            }

            // A parent is always shallower than its child, so depth then id puts parents first.
            $commentIds = [];
            foreach ($comments->sortBy([['depth', 'asc'], ['id', 'asc']]) as $id => $row) {
                $comment = BlogComment::firstOrNew(['legacy_id' => $id]);
                $comment->fill([
                    'blog_post_id' => $postIds[(int) $row->post_id],
                    'parent_id' => (int) $row->parent === 0 ? null : $commentIds[(int) $row->parent],
                    'status' => $row->status,
                    'body' => $row->text,
                    'posted_at' => $row->datetime,
                    'legacy_author_id' => (int) $row->contact_id,
                    'author_name' => $row->name,
                    'author_email' => $row->email,
                    'author_site' => $row->site,
                    'auth_provider' => $row->auth_provider,
                    'ip' => $row->ip === null ? null : (int) $row->ip,
                ]);
                $this->save($comment, $summary, 'comments');
                $summary->comments++;
                $commentIds[$id] = $comment->id;
                $row->status === 'deleted' && $summary->commentsDeleted++;
                (int) $row->depth >= 1 && $summary->replies++;
                (int) $row->depth >= 2 && $summary->repliesToReplies++;
            }

            // Rows legacy no longer carries; the hand-made ones (legacy_id NULL) stay. Params belong to the posts
            // of legacy only: a hand-made post keeps whatever it has.
            $summary->pruned += BlogPostParam::whereIn('blog_post_id', array_values($postIds))->whereNotIn('id', $kept)->delete();
            $summary->pruned += BlogComment::whereNotNull('legacy_id')->whereNotIn('legacy_id', $comments->keys()->all())->delete();
            $summary->pruned += BlogPost::whereNotNull('legacy_id')->whereNotIn('legacy_id', $posts->keys()->all())->delete();
            $summary->pruned += Blog::whereNotNull('legacy_id')->whereNotIn('legacy_id', $blogs->keys()->all())->delete();
        });

        return $summary;
    }

    private function assertKnown($blogs, $posts, $comments, $params): void
    {
        $bad = [];

        foreach ($blogs as $id => $b) {
            isset(self::LOCALES[$b->mylang_locale]) || $bad[] = "blog {$id}: unknown locale";
            in_array($b->status, self::BLOG_STATUSES, true) || $bad[] = "blog {$id}: unknown status";
        }
        foreach ($posts as $id => $p) {
            $blog = $blogs[(int) $p->blog_id] ?? null;
            if ($blog === null) {
                $bad[] = "post {$id}: blog not in source";
            } elseif ((string) $p->mylang_locale !== '' && (self::LOCALES[$p->mylang_locale] ?? null) !== (self::LOCALES[$blog->mylang_locale] ?? null)) {
                $bad[] = "post {$id}: language contradicts its blog";
            }
            in_array($p->status, self::POST_STATUSES, true) || $bad[] = "post {$id}: unknown status";
        }
        foreach ($comments as $id => $c) {
            $post = $posts[(int) $c->post_id] ?? null;
            if ($post === null) {
                $bad[] = "comment {$id}: post not in source";
            } elseif ((int) $post->blog_id !== (int) $c->blog_id) {
                $bad[] = "comment {$id}: blog is not its post's blog";
            }
            in_array($c->status, self::COMMENT_STATUSES, true) || $bad[] = "comment {$id}: unknown status";
            if ((int) $c->parent !== 0) {
                $parent = $comments[(int) $c->parent] ?? null;
                if ($parent === null) {
                    $bad[] = "comment {$id}: parent not in source";
                } elseif ((int) $parent->post_id !== (int) $c->post_id) {
                    $bad[] = "comment {$id}: parent is on another post";
                } elseif ((int) $parent->depth >= (int) $c->depth) {
                    $bad[] = "comment {$id}: parent is not shallower";
                }
            }
        }

        foreach ($params as $p) {
            isset($posts[(int) $p->post_id]) || $bad[] = "param {$p->post_id}:{$p->name}: post not in source";
        }

        if ($bad !== []) {
            throw new RuntimeException('blog rows outside the known sets, nothing imported: '.implode('; ', $bad));
        }
    }

    private function save(Model $model, BlogImportSummary $summary, string $kind): void
    {
        $created = ! $model->exists;
        $changed = $model->isDirty();
        $model->save();

        $suffix = $created ? 'Created' : ($changed ? 'Updated' : 'Unchanged');
        $summary->{$kind.$suffix}++;
    }
}
