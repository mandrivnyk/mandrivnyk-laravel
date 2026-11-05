<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * P-631: `blog_posts.featured_image` - the picture of a post, as the side catalogue and the home page show it.
 *
 * The blog came from legacy without one: the owner's check of 05.11 found no image column on `blog_posts`,
 * nothing but `seo_*` in `blog_post_params`, and practically no pictures inside the bodies (one base64
 * spacer). So the picture is a FIELD, added here, and the owner fills it himself - variant A of his card.
 *
 * A path under `public/storage`, like every other picture a person uploads in this project (the brand mark,
 * P-548). NULL means nobody has chosen one, and the storefront then shows the post without a thumbnail -
 * the layout holds either way.
 *
 * Self-contained, reads no application code (P-99).
 *
 * down(): drops the column, and refuses while any row holds a picture a person chose, naming the number -
 * the same stance as P-110 and P-620.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('blog_posts', 'featured_image')) {
            return;
        }

        Schema::table('blog_posts', function (Blueprint $table) {
            $table->string('featured_image')->nullable()->after('title');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('blog_posts', 'featured_image')) {
            return;
        }

        $entered = DB::table('blog_posts')->whereNotNull('featured_image')->count();
        if ($entered > 0) {
            throw new RuntimeException(
                "P-631: cannot roll back, {$entered} posts have a featured_image chosen by a person. "
                .'Dropping the column would lose it; clear them first if that is meant.'
            );
        }

        Schema::table('blog_posts', function (Blueprint $table) {
            $table->dropColumn('featured_image');
        });
    }
};
