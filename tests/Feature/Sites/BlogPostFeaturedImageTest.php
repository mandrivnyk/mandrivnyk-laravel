<?php

namespace Tests\Feature\Sites;

use App\Modules\Content\Models\Blog;
use App\Modules\Content\Models\BlogPost;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-631: a post of the blog carries a picture of its own, and the lists that name a post show it.
 *
 * Why a field and not something read out of the post: the owner's check of 05.11 found no image column on
 * `blog_posts`, nothing but `seo_*` beside them, and practically no pictures inside the bodies - one of
 * them held a base64 spacer. So he chose variant A: a field he fills himself.
 *
 * The claim here is the one that matters for a list: WITH a picture the row shows it, WITHOUT one the row
 * is the title alone and nothing about the block changes. Both are asked of the two places that list posts -
 * the side catalogue of a category page and the journal of the home.
 */
class BlogPostFeaturedImageTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    private function blogWith(?string $image): BlogPost
    {
        $blog = Blog::create(['locale' => 'uk', 'slug' => 'turistichniy-prokat-mandrivnyk', 'name' => 'Блог', 'status' => 'public', 'sort' => 0]);

        return $blog->posts()->create([
            'slug' => 'p631-post', 'title' => 'Що взяти в похід', 'status' => 'published',
            'published_at' => '2026-02-19 10:00:00', 'body' => '<p>текст</p>', 'featured_image' => $image,
        ]);
    }

    public function test_the_side_catalogue_shows_the_picture_of_a_post_and_holds_its_shape_without_one(): void
    {
        $this->category('p631-cat', uk: 'Намети');
        $post = $this->blogWith('blog/p631.jpg');

        $html = $this->get($this->at('/category/p631-cat/'))->assertOk()->getContent();
        $this->assertSame(1, preg_match('~<a href="[^"]+" class="ct-sidebar-post">\s*<img src="([^"]+)" alt="" width="400" height="300" loading="lazy">\s*<span>Що взяти в похід</span>~', $html, $m), 'the picture stands before the title and carries the 4:3 the browser reserves for it (P-653, the owner 03.12)');
        $this->assertStringContainsString(Storage::disk('public')->url('blog/p631.jpg'), $m[1]);

        // The same post with nothing chosen: the title alone, the row and the block unchanged.
        $post->update(['featured_image' => null]);
        $bare = $this->get($this->at('/category/p631-cat/'))->assertOk()->getContent();
        $this->assertSame(1, preg_match('~<a href="[^"]+" class="ct-sidebar-post">\s*<span>Що взяти в похід</span>~', $bare), 'the row is the title alone');
        $this->assertStringNotContainsString('<img src="" ', $bare, 'no empty picture is printed');
        $this->assertSame(substr_count($html, 'ct-sidebar-post'), substr_count($bare, 'ct-sidebar-post'), 'the same rows either way');
    }

    public function test_the_journal_of_the_home_shows_it_too_and_falls_back_to_the_kits_ground(): void
    {
        $post = $this->blogWith('blog/p631.jpg');

        $html = $this->get($this->at('/'))->assertOk()->getContent();
        $this->assertSame(1, preg_match('~<div class="article-photo"><img src="[^"]*blog/p631\.jpg" alt="" width="400" height="300" loading="lazy"></div>~', $html), 'the card of the journal carries the picture');

        $post->update(['featured_image' => null]);
        $bare = $this->get($this->at('/'))->assertOk()->getContent();
        $this->assertSame(1, preg_match('~<div class="article-photo editorial-photo scene-[0-2]"></div>~', $bare), 'and the kit\'s own ground where there is none');
    }

    public function test_the_column_is_nullable_and_the_model_may_fill_it(): void
    {
        $post = $this->blogWith(null);
        $this->assertNull($post->fresh()->featured_image);

        $post->fill(['featured_image' => 'blog/other.jpg'])->save();
        $this->assertSame('blog/other.jpg', $post->fresh()->featured_image, 'the field is fillable, so a form can write it');
    }
}
