<?php

namespace Tests\Feature\Content;

use App\Models\User;
use App\Modules\Content\Filament\Resources\BlogPosts\BlogPostResource;
use App\Modules\Content\Filament\Resources\BlogPosts\Pages\EditBlogPost;
use App\Modules\Content\Models\Blog;
use App\Modules\Content\Models\BlogPost;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * P-638: the screen edits the POST, not only its picture - the owner asked on 08.11 where the rest of it was.
 *
 * Asked through Livewire and not by reading the schema: a Filament form outside its component has no
 * component to answer `getLivewire()`, and what matters here is what a SAVE does anyway.
 */
class BlogPostEditorTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->fullAccess()->create(['name' => 'Власниця Олена']);
    }

    /** Named `aPost` and not `post`: `TestCase::post()` is the HTTP helper, and shadowing it is a FATAL that takes the whole run down, this worker's and a neighbour's alike. */
    private function aPost(): BlogPost
    {
        $blog = Blog::create(['legacy_id' => 1, 'locale' => 'uk', 'slug' => 'blog-uk', 'name' => 'Блог', 'status' => 'public', 'sort' => 0]);

        return BlogPost::create([
            'legacy_id' => 2,
            'blog_id' => $blog->id,
            'slug' => 'skis',
            'title' => 'Як підібрати бігові лижі',
            'status' => 'published',
            'published_at' => '2026-01-09 10:00:00',
            'body' => '<p>легасі</p>',
            'body_before_cut' => null,
            'cut_link_label' => null,
            'comments_allowed' => true,
            'meta_title' => null,
            'meta_keywords' => null,
            'meta_description' => null,
            'legacy_author_id' => 1,
            'author_name' => '',
        ]);
    }

    public function test_every_field_of_a_post_is_on_the_form_and_a_save_keeps_it(): void
    {
        $post = $this->aPost();
        Livewire::actingAs($this->admin())->test(EditBlogPost::class, ['record' => $post->getKey()])
            ->assertFormSet(['title' => 'Як підібрати бігові лижі', 'slug' => 'skis', 'status' => 'published', 'body' => '<p>легасі</p>'])
            ->fillForm([
                'title' => 'Як підібрати бігові лижі та палиці',
                'slug' => 'skis-and-poles',
                'body' => '<p>наш текст</p>',
                'body_before_cut' => '<p>тизер</p>',
                'cut_link_label' => 'Читати далі',
                'status' => 'draft',
                'author_name' => 'Власник',
                'meta_title' => 'Лижі напрокат',
                'meta_description' => 'Як підібрати',
                'meta_keywords' => 'лижі, палиці',
                'comments_allowed' => false,
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $saved = $post->fresh();
        $this->assertSame('Як підібрати бігові лижі та палиці', $saved->title);
        $this->assertSame('skis-and-poles', $saved->slug);
        $this->assertSame('<p>наш текст</p>', $saved->body);
        $this->assertSame('<p>тизер</p>', $saved->body_before_cut);
        $this->assertSame('Читати далі', $saved->cut_link_label);
        $this->assertSame('draft', $saved->status);
        $this->assertSame('Власник', $saved->author_name);
        $this->assertSame('Лижі напрокат', $saved->meta_title);
        $this->assertSame('Як підібрати', $saved->meta_description);
        $this->assertSame('лижі, палиці', $saved->meta_keywords);
        $this->assertFalse((bool) $saved->comments_allowed);
    }

    public function test_the_save_marks_the_post_as_ours_so_the_import_stops_writing_it(): void
    {
        $post = $this->aPost();
        $this->assertNull($post->ours_since, 'a post straight from the legacy is the legacy\'s');
        Livewire::actingAs($this->admin())->test(EditBlogPost::class, ['record' => $post->getKey()])
            ->fillForm(['title' => 'Наш заголовок'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertNotNull($post->fresh()->ours_since, 'without this the next content:blog:import undoes the edit');
    }

    public function test_the_address_must_stay_unique_inside_its_blog(): void
    {
        $post = $this->aPost();
        BlogPost::create([
            'legacy_id' => 4, 'blog_id' => $post->blog_id, 'slug' => 'tents', 'title' => 'Намети', 'status' => 'published',
            'published_at' => '2026-01-10 10:00:00', 'body' => '<p>x</p>', 'comments_allowed' => true,
            'legacy_author_id' => 1, 'author_name' => '',
        ]);
        Livewire::actingAs($this->admin())->test(EditBlogPost::class, ['record' => $post->getKey()])
            ->fillForm(['slug' => 'tents'])
            ->call('save')
            ->assertHasFormErrors(['slug']);

        $this->assertSame('skis', $post->fresh()->slug, 'and nothing was written');
    }

    public function test_the_screen_still_neither_creates_nor_deletes(): void
    {
        // The card's first fork, taken as it says: the posts are the legacy's, and a new one needs a
        // language, a blog and an address nobody has chosen - a decision, not a form.
        $this->assertFalse(BlogPostResource::canCreate());
        $this->assertFalse(BlogPostResource::canDeleteAny());
        $this->assertFalse(BlogPostResource::canDelete($this->aPost()));
    }
}
