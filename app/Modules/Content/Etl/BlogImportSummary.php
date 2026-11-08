<?php

namespace App\Modules\Content\Etl;

/**
 * Counters printed by `content:blog:import` — P-313.
 */
class BlogImportSummary
{
    public int $blogs = 0;

    public int $blogsCreated = 0;

    public int $blogsUpdated = 0;

    public int $blogsUnchanged = 0;

    public int $posts = 0;

    public int $postsCreated = 0;

    public int $postsUpdated = 0;

    public int $postsUnchanged = 0;

    public int $comments = 0;

    public int $commentsCreated = 0;

    public int $commentsUpdated = 0;

    public int $commentsUnchanged = 0;

    /** Comments with status 'deleted' (they come across). */
    public int $commentsDeleted = 0;

    /** Comments that answer another comment (depth 1 or more). */
    public int $replies = 0;

    /** Comments that answer an answer (depth 2 or more). */
    public int $repliesToReplies = 0;

    public int $params = 0;

    public int $paramsCreated = 0;

    public int $paramsUpdated = 0;

    public int $paramsUnchanged = 0;

    /** @var list<string> `post_id:name` of the params whose key legacy is not known to write; carried all the same. */
    public array $paramsOutsideTheSet = [];

    /** Rows deleted because legacy no longer has them. */
    public int $pruned = 0;

    /** P-638: posts left as they are because a person edited them in the admin (OurBlogPosts). */
    public int $ours = 0;
}
