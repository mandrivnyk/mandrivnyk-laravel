<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * docs/tasks/P-328-the-post-pairs-are-in-the-data-now.md.
 *
 * `blog_post_params` <- legacy `blog_post_params` (`post_id`, `name`, `value`; PRIMARY KEY (post_id, name)).
 * Legacy has no id of its own here: the row is named by its post and its key, so ours is too - the post
 * carries `legacy_id`, the pair (`blog_post_id`, `name`) is the natural key the importer upserts by.
 * The foreign key legacy lacks (MyISAM) is added; `name` and `value` come across byte for byte.
 *
 * What the keys mean (written by legacy/prokat/tools/seo/blog-winter-articles.sql):
 * `seo_hreflang_uk` / `seo_hreflang_ru` - the address of the same post in each language,
 * `seo_category_url` / `seo_category_title` - the category the post links to, `seo_product_ids` - the
 * products it shows.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('blog_post_params', function (Blueprint $table) {
            $table->id();
            $table->foreignId('blog_post_id')
                ->constrained('blog_posts', 'id', 'blog_post_params_blog_post_id_foreign')
                ->cascadeOnDelete();
            $table->string('name', 255);
            $table->text('value');
            $table->timestamps();

            $table->unique(['blog_post_id', 'name'], 'blog_post_params_post_name_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('blog_post_params');
    }
};
