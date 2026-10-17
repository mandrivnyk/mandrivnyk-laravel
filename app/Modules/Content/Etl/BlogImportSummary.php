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

    /** Rows deleted because legacy no longer has them. */
    public int $pruned = 0;
}
