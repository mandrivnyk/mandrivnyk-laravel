<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * P-638: `blog_posts.ours_since` - the moment a person first edited a post in the admin.
 *
 * Until this card the blog screen edited the PICTURE and nothing else (P-631), and the picture survived a
 * re-import only because `BlogImporter` never wrote that column. The editor of this card writes the title,
 * the body, the teaser, the SEO, the status, the date and the author - every one of which the importer DOES
 * write - so without a mark the next `content:blog:import` would quietly undo the owner's work.
 *
 * The same shape and the same stance as `static_pages.ours_since` (P-550): the mark is set once, at the
 * first edit, and the application never clears it. Giving a post back to legacy would be a decision, and
 * nothing in the code makes it.
 *
 * Self-contained, reads no application code (P-99).
 *
 * down(): drops the column, and refuses while any post is ours, naming the number - the same stance as
 * P-110, P-620 and P-631. Dropping it would not lose the edited TEXT, but it would lose the fact that the
 * text is a person's, and the next import would overwrite it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('blog_posts', 'ours_since')) {
            return;
        }

        Schema::table('blog_posts', function (Blueprint $table) {
            $table->timestamp('ours_since')->nullable()->after('legacy_author_id');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('blog_posts', 'ours_since')) {
            return;
        }

        $ours = DB::table('blog_posts')->whereNotNull('ours_since')->count();
        if ($ours > 0) {
            throw new RuntimeException(
                "P-638: cannot roll back, {$ours} posts were edited in the admin and are ours. "
                .'Dropping the column would hand them back to the legacy import, which would overwrite them.'
            );
        }

        Schema::table('blog_posts', function (Blueprint $table) {
            $table->dropColumn('ours_since');
        });
    }
};
