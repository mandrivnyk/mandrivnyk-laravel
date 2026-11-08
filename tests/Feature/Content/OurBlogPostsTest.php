<?php

namespace Tests\Feature\Content;

use App\Modules\Content\Etl\BlogImporter;
use App\Modules\Content\Etl\BlogReconciler;
use App\Modules\Content\Models\BlogPost;
use App\Modules\Content\OurBlogPosts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\Content\FakeLegacyBlogSource;
use Tests\TestCase;

/**
 * P-638: a post edited in the admin is OURS. The import does not write it, the reconciliation does not
 * compare its text and SAYS how many posts that is, and a post nobody edited is compared as it always was.
 *
 * This is the half of the card without which the editor is temporary. P-631 added one field, the picture,
 * and it survived a re-import only because `BlogImporter` never names that column; every field the editor
 * of this card writes IS named there, so an unmarked post would be undone by the next run.
 */
class OurBlogPostsTest extends TestCase
{
    use RefreshDatabase;

    private function legacy(): FakeLegacyBlogSource
    {
        return (new FakeLegacyBlogSource)
            ->blog(1, 'blog-uk', 'Прокат', 'uk_UA')
            ->post(2, 1, 'skis', 'Як підібрати лижі', '<p>легасі</p>', 'published', 'uk_UA')
            ->post(4, 1, 'tents', 'Намети', '<p>легасі теж</p>', 'published', 'uk_UA');
    }

    private function edited(int $legacyId): BlogPost
    {
        $post = BlogPost::where('legacy_id', $legacyId)->firstOrFail();
        $post->fill([
            'title' => 'НАШ ЗАГОЛОВОК',
            'body' => '<p>наш текст</p>',
            'body_before_cut' => '<p>наш тизер</p>',
            'cut_link_label' => 'далі',
            'status' => 'draft',
            'meta_title' => 'наш seo',
            'author_name' => 'Власник',
        ])->save();
        OurBlogPosts::mark($post);

        return $post->fresh();
    }

    public function test_a_second_import_does_not_overwrite_the_post_we_edited(): void
    {
        $source = $this->legacy();
        (new BlogImporter($source))->import();
        $ours = $this->edited(2)->only(['title', 'body', 'body_before_cut', 'cut_link_label', 'status', 'meta_title', 'author_name']);

        // The legacy moves on: every one of those fields changes at the source.
        $source->post(2, 1, 'skis-new', 'Легасі переписав', '<p>легасі переписав</p>', 'deadline', 'uk_UA');
        $summary = (new BlogImporter($source))->import();

        $this->assertSame(1, $summary->ours, 'the run says it left a post alone');
        $this->assertSame($ours, BlogPost::where('legacy_id', 2)->firstOrFail()->only(array_keys($ours)));
        $this->assertSame('skis', BlogPost::where('legacy_id', 2)->value('slug'), 'the address is ours too');

        // And the post nobody edited moved with the legacy, so the skip is about the mark and not the run.
        $source->post(4, 1, 'tents', 'Намети НОВІ', '<p>нове</p>', 'published', 'uk_UA');
        (new BlogImporter($source))->import();
        $this->assertSame('Намети НОВІ', BlogPost::where('legacy_id', 4)->value('title'));
    }

    public function test_the_mark_is_set_once_and_the_application_never_clears_it(): void
    {
        (new BlogImporter($this->legacy()))->import();
        $post = $this->edited(2);
        $first = $post->ours_since;

        $this->assertNotNull($first);

        $post->fill(['title' => 'Ще раз'])->save();
        OurBlogPosts::mark($post);

        $this->assertEquals($first, $post->fresh()->ours_since, 'a later edit leaves the moment where it was');
        $this->assertSame([2], OurBlogPosts::legacyIds());
        $this->assertSame([$post->id], OurBlogPosts::ids());
    }

    public function test_the_reconciliation_skips_our_post_and_says_how_many(): void
    {
        $source = $this->legacy();
        (new BlogImporter($source))->import();

        // Before anything is ours the two posts are compared, and they match.
        $this->assertTrue((new BlogReconciler($source))->run()->ok);

        $this->edited(2);

        $report = (new BlogReconciler($source))->run();
        $lines = implode("\n", $report->lines);
        $this->assertTrue($report->ok, $lines);
        $this->assertStringContainsString('Статті, правлені в нас', $lines);
        $this->assertStringContainsString('звірено 1 із 2, 1 пропущено', $lines, 'a green run must not be silent about what it did not look at');
        $this->assertStringContainsString('legacy id: 2', $lines);
    }

    public function test_a_post_nobody_edited_is_still_compared_byte_for_byte(): void
    {
        $source = $this->legacy();
        (new BlogImporter($source))->import();
        $this->edited(2);

        // Post 4 is not ours; breaking it has to turn the reconciliation red.
        BlogPost::where('legacy_id', 4)->update(['body' => '<p>зіпсовано</p>']);

        $this->assertFalse((new BlogReconciler($source))->run()->ok);
    }
}
