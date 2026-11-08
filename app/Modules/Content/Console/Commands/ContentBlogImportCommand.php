<?php

namespace App\Modules\Content\Console\Commands;

use App\Modules\Content\Etl\BlogImporter;
use App\Modules\Content\Etl\BlogReconciler;
use Illuminate\Console\Command;

/**
 * docs/tasks/P-313-the-blog-data.md. Requires the `legacy` compose profile up.
 * Writes only `blogs`, `blog_posts` and `blog_comments`.
 */
class ContentBlogImportCommand extends Command
{
    protected $signature = 'content:blog:import
        {--verify : Run content:blog:verify immediately after importing}';

    protected $description = 'Import the blogs, posts, comments and post params (blog_*) from the legacy prokat database';

    public function __construct(
        private readonly BlogImporter $importer,
        private readonly BlogReconciler $reconciler,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $this->components->info('Importing blogs from legacy-db (prokat)...');

        $s = $this->importer->import();

        $this->components->info("Blogs: {$s->blogs} (created {$s->blogsCreated}, updated {$s->blogsUpdated}, unchanged {$s->blogsUnchanged})");
        $this->components->info("Posts: {$s->posts} (created {$s->postsCreated}, updated {$s->postsUpdated}, unchanged {$s->postsUnchanged})");
        $this->components->info("Comments: {$s->comments} (created {$s->commentsCreated}, updated {$s->commentsUpdated}, unchanged {$s->commentsUnchanged}); deleted in legacy {$s->commentsDeleted}, replies {$s->replies}, replies to replies {$s->repliesToReplies}");
        $this->components->info("Post params: {$s->params} (created {$s->paramsCreated}, updated {$s->paramsUpdated}, unchanged {$s->paramsUnchanged}); keys outside the known five: ".($s->paramsOutsideTheSet === [] ? 'none' : implode(', ', $s->paramsOutsideTheSet)));
        $this->components->info("Pruned as gone from legacy: {$s->pruned}");
        // P-638: a run that left posts alone must not read like one that wrote them.
        $this->components->info("Ours, edited in the admin and left untouched (P-638): {$s->ours} posts");

        if (! $this->option('verify')) {
            return self::SUCCESS;
        }

        $this->newLine();
        $this->components->info('Running content:blog:verify...');
        $report = $this->reconciler->run();
        foreach ($report->lines as $line) {
            $this->line($line);
        }

        return $report->ok ? self::SUCCESS : self::FAILURE;
    }
}
