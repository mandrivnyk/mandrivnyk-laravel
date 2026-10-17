<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * docs/tasks/P-313-the-blog-data.md.
 *
 * `blogs` + `blog_posts` + `blog_comments` <- legacy `blog_blog`, `blog_post`, `blog_comment`.
 * The language belongs to the BLOG: the two legacy blogs are two separate blogs, each with its
 * own slug and its own posts (`/news/` is Russian, `/turistichniy-prokat-mandrivnyk/` is
 * Ukrainian), not one blog with two translations. A post has no language column of its own;
 * it has the language of its blog. Nothing in the dump links a post of one blog to a post of
 * the other, so no pair column exists here.
 *
 * Structure fixed, content untouched: the nested-set columns of a comment (`left`, `right`,
 * `depth`) become a `parent_id` foreign key; the cache counter `blog_blog.qty` is not carried;
 * `comment.blog_id` is redundant with the post and is not carried. Codes are `varchar(16)`,
 * no `enum`. Every text comes across byte for byte.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('blogs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('legacy_id')->nullable()->unique();
            $table->string('locale', 5);
            $table->string('slug')->unique();
            $table->string('name');
            // 'public' or 'private', as legacy has it.
            $table->string('status', 16)->default('public');
            $table->unsignedInteger('sort')->default(0);
            $table->timestamps();
        });

        Schema::create('blog_posts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('legacy_id')->nullable()->unique();
            $table->foreignId('blog_id')
                ->constrained('blogs', 'id', 'blog_posts_blog_id_foreign')
                ->cascadeOnDelete();
            $table->string('slug');
            $table->string('title');
            // 'draft', 'deadline', 'scheduled' or 'published', as legacy has it.
            $table->string('status', 16)->default('draft');
            $table->dateTime('published_at')->nullable();
            $table->mediumText('body');
            $table->text('body_before_cut')->nullable();
            $table->string('cut_link_label')->nullable();
            $table->boolean('comments_allowed')->default(true);
            $table->string('meta_title')->nullable();
            $table->text('meta_keywords')->nullable();
            $table->text('meta_description')->nullable();
            // The Webasyst contact that wrote it; we have no contacts table to point at.
            $table->unsignedInteger('legacy_author_id')->default(0);
            $table->string('author_name', 150)->nullable();
            $table->timestamps();

            $table->unique(['blog_id', 'slug'], 'blog_posts_blog_id_slug_unique');
            $table->index(['blog_id', 'status', 'published_at'], 'blog_posts_feed_index');
        });

        Schema::create('blog_comments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('legacy_id')->nullable()->unique();
            $table->foreignId('blog_post_id')
                ->constrained('blog_posts', 'id', 'blog_comments_blog_post_id_foreign')
                ->cascadeOnDelete();
            $table->unsignedBigInteger('parent_id')->nullable();
            // 'approved' or 'deleted', as legacy has it.
            $table->string('status', 16)->default('approved');
            $table->text('body');
            $table->dateTime('posted_at');
            $table->unsignedInteger('legacy_author_id')->default(0);
            $table->string('author_name')->nullable();
            $table->string('author_email')->nullable();
            $table->string('author_site')->nullable();
            $table->string('auth_provider', 100)->nullable();
            // IPv4 as legacy stores it: a signed 32-bit integer.
            $table->integer('ip')->nullable();
            $table->timestamps();

            $table->foreign('parent_id', 'blog_comments_parent_id_foreign')
                ->references('id')->on('blog_comments')->cascadeOnDelete();
            $table->index(['blog_post_id', 'status'], 'blog_comments_post_status_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('blog_comments');
        Schema::dropIfExists('blog_posts');
        Schema::dropIfExists('blogs');
    }
};
