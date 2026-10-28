<?php

namespace Tests\Feature\Content;

use App\Modules\Content\Etl\BlogImporter;
use App\Modules\Content\Etl\BlogReconciler;
use App\Modules\Content\Models\Blog;
use App\Modules\Content\Models\BlogComment;
use App\Modules\Content\Models\BlogPost;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\Support\Content\FakeLegacyBlogSource;
use Tests\TestCase;

/**
 * P-313: transformation rules against fixtures; no real legacy connection.
 */
class BlogImportTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): FakeLegacyBlogSource
    {
        $html = "<p>Ñandu &amp; Nandu</p>\r\n  <a href=\"/x\">  як є  </a>  \n";

        return (new FakeLegacyBlogSource)
            ->blog(1, 'news-ru', 'Прокат', 'ru_RU')
            ->blog(3, 'blog-uk', 'Прокат', 'uk_UA', 'public', 1)
            ->post(2, 1, 'post-ru', 'Заголовок', $html, 'published', 'ru_RU')
            ->post(4, 1, 'post-ru-2', 'Другий', '<p>x</p>', 'published', null)
            ->post(7, 3, 'post-uk', 'Заголовок', '<p>100% _ \\ текст</p>', 'published', '')
            ->post(8, 3, 'post-uk-draft', 'Чернетка', '<p>y</p>', 'draft', 'uk_UA')
            ->comment(1, 2, 'Коментар 100% _ ')
            ->comment(2, 2, 'Відповідь', 1, 1, 'approved')
            ->comment(3, 2, 'Відповідь на відповідь', 2, 2, 'deleted');
    }

    public function test_language_belongs_to_the_blog_and_the_two_blogs_stay_separate(): void
    {
        $summary = (new BlogImporter($this->fixture()))->import();

        $this->assertSame([2, 4, 3], [$summary->blogs, $summary->posts, $summary->comments]);
        $this->assertSame('ru', Blog::where('legacy_id', 1)->value('locale'));
        $this->assertSame('uk', Blog::where('legacy_id', 3)->value('locale'));
        $this->assertSame(['news-ru', 'blog-uk'], Blog::orderBy('legacy_id')->pluck('slug')->all());
        $this->assertSame(3, (int) BlogPost::where('legacy_id', 7)->first()->blog->legacy_id);
        $this->assertFalse(Schema::hasColumn('blog_posts', 'locale'));
        $this->assertSame(['published', 'draft'], BlogPost::where('blog_id', Blog::where('legacy_id', 3)->value('id'))->orderBy('legacy_id')->pluck('status')->all());
    }

    public function test_replies_are_linked_and_deleted_ones_come_across_and_are_counted(): void
    {
        $summary = (new BlogImporter($this->fixture()))->import();

        $this->assertSame(2, $summary->commentsDeleted);
        $this->assertSame(2, $summary->replies);
        $this->assertSame(1, $summary->repliesToReplies);
        $this->assertSame(BlogComment::where('legacy_id', 1)->value('id'), BlogComment::where('legacy_id', 2)->value('parent_id'));
        $this->assertNull(BlogComment::where('legacy_id', 1)->value('parent_id'));
        $this->assertSame(-1062731775, BlogComment::where('legacy_id', 1)->value('ip'));
    }

    public function test_text_comes_across_byte_for_byte(): void
    {
        $source = $this->fixture();
        (new BlogImporter($source))->import();

        foreach ($source->posts() as $row) {
            $p = BlogPost::where('legacy_id', $row->id)->first();
            $this->assertSame($row->text, $p->body);
            $this->assertSame($row->title, $p->title);
            $this->assertSame($row->url, $p->slug);
            $this->assertSame($row->meta_description, $p->meta_description);
            $this->assertNull($p->meta_keywords);
        }
        foreach ($source->comments() as $row) {
            $this->assertSame($row->text, BlogComment::where('legacy_id', $row->id)->first()->body);
        }
    }

    public function test_a_second_run_changes_nothing(): void
    {
        $source = $this->fixture();
        (new BlogImporter($source))->import();
        $dump = fn () => [Blog::orderBy('id')->get()->toJson(), BlogPost::orderBy('id')->get()->toJson(), BlogComment::orderBy('id')->get()->toJson()];
        $before = $dump();

        $second = (new BlogImporter($source))->import();

        $this->assertSame($before, $dump());
        $this->assertSame([0, 0, 2], [$second->blogsCreated, $second->blogsUpdated, $second->blogsUnchanged]);
        $this->assertSame([0, 0, 4], [$second->postsCreated, $second->postsUpdated, $second->postsUnchanged]);
        $this->assertSame([0, 0, 3], [$second->commentsCreated, $second->commentsUpdated, $second->commentsUnchanged]);
    }

    public function test_a_changed_row_updates_in_place_and_a_gone_row_is_pruned(): void
    {
        $source = $this->fixture();
        (new BlogImporter($source))->import();
        $id = BlogPost::where('legacy_id', 4)->value('id');

        $source->post(4, 1, 'post-ru-2', 'Другий 2', '<p>new</p>', 'published', null)->removeComment(3);
        $summary = (new BlogImporter($source))->import();

        $this->assertSame('Другий 2', BlogPost::find($id)->title);
        $this->assertSame(1, $summary->postsUpdated);
        $this->assertSame(1, $summary->pruned);
        $this->assertSame(2, BlogComment::count());
    }

    public function test_the_author_name_is_the_contacts_name_and_a_post_without_one_stays_empty(): void
    {
        $source = $this->fixture()->author(2, 1, 'Руденко Артем')->author(4, 3, 'rudenko.el');
        $first = (new BlogImporter($source))->import();

        $this->assertSame('Руденко Артем', BlogPost::where('legacy_id', 2)->value('author_name'));
        $this->assertSame('rudenko.el', BlogPost::where('legacy_id', 4)->value('author_name'));
        $this->assertSame(['', ''], BlogPost::whereIn('legacy_id', [7, 8])->orderBy('legacy_id')->pluck('author_name')->all());
        $this->assertSame(2, BlogPost::whereNotNull('legacy_id')->where('author_name', '<>', '')->count());
        $this->assertSame(4, $first->postsCreated);

        $again = (new BlogImporter($source))->import();
        $this->assertSame([0, 0, 4], [$again->postsCreated, $again->postsUpdated, $again->postsUnchanged]);

        $report = (new BlogReconciler($source))->run();
        $text = implode("\n", $report->lines);
        $this->assertTrue($report->ok, $text);
        $this->assertStringContainsString('blog_posts: з іменем автора (COUNT; легасі = ім’я контакту, P-363): legacy=2 app=2', $text);
        $this->assertStringContainsString('blog_posts: без імені автора (COUNT; тег Person не пишеться): legacy=2 app=2', $text);
        $this->assertStringNotContainsString('Руденко', $text);
    }

    public function test_a_name_that_differs_only_by_a_diacritic_turns_the_report_red(): void
    {
        $source = $this->fixture()->author(2, 1, 'Ñandu');
        (new BlogImporter($source))->import();
        BlogPost::where('legacy_id', 2)->update(['author_name' => 'Nandu']);

        $this->assertFalse((new BlogReconciler($source))->run()->ok);
    }

    public function test_hand_made_rows_are_left_alone(): void
    {
        $blog = Blog::create(['locale' => 'uk', 'slug' => 'own', 'name' => 'Own']);

        (new BlogImporter($this->fixture()))->import();

        $this->assertTrue(Blog::whereKey($blog->id)->exists());
    }

    public function test_values_outside_the_known_sets_stop_the_run_naming_the_id(): void
    {
        $cases = [
            'blog 9: unknown locale' => fn ($s) => $s->blog(9, 'de', 'De', 'de_DE'),
            'blog 9: unknown status' => fn ($s) => $s->blog(9, 'x', 'X', 'uk_UA', 'hidden'),
            'post 77: unknown status' => fn ($s) => $s->post(77, 1, 'p', 'P', 'x', 'archived'),
            'post 77: language contradicts its blog' => fn ($s) => $s->post(77, 1, 'p', 'P', 'x', 'published', 'uk_UA'),
            'post 77: blog not in source' => fn ($s) => $s->post(77, 5, 'p', 'P', 'x'),
            'comment 77: parent not in source' => fn ($s) => $s->comment(77, 2, 'x', 99, 1),
            'comment 77: unknown status' => fn ($s) => $s->comment(77, 2, 'x', 0, 0, 'spam'),
            'comment 77: blog is not its post' => fn ($s) => $s->comment(77, 2, 'x', 0, 0, 'deleted', 3),
            'comment 77: parent is on another post' => fn ($s) => $s->comment(77, 7, 'x', 1, 1),
        ];

        foreach ($cases as $expected => $mutate) {
            $source = $this->fixture();
            $mutate($source);
            try {
                (new BlogImporter($source))->import();
                $this->fail("expected a RuntimeException for: {$expected}");
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString($expected, $e->getMessage());
            }
            $this->assertSame(0, Blog::count(), $expected);
        }
    }

    public function test_the_reconciliation_matches_a_clean_import_and_catches_a_changed_byte(): void
    {
        $source = $this->fixture();
        (new BlogImporter($source))->import();

        $ok = (new BlogReconciler($source))->run();
        $this->assertTrue($ok->ok, implode("\n", $ok->lines));
        $text = implode("\n", $ok->lines);
        $this->assertStringContainsString('[OK] blogs (COUNT): legacy=2 app=2', $text);
        $this->assertStringContainsString('[OK] блог 3: опублікованих постів: legacy=1 app=1', $text);

        // Same letters, one diacritic apart: an accent-blind comparison would not notice.
        BlogPost::where('legacy_id', 2)->update(['body' => str_replace('Ñ', 'N', $source->posts()->firstWhere('id', 2)->text)]);
        $bad = (new BlogReconciler($source))->run();
        $this->assertFalse($bad->ok);
        $this->assertStringContainsString('розбіжність, legacy_id: 2', implode("\n", $bad->lines));
    }

    public function test_a_value_in_a_column_nobody_carries_turns_the_report_red(): void
    {
        $source = $this->fixture();
        (new BlogImporter($source))->import();
        $source->notCarried['blog_post_params'] = 4;

        $report = (new BlogReconciler($source))->run();

        $this->assertFalse($report->ok);
        $this->assertStringContainsString('[MISMATCH] blog_post_params', implode("\n", $report->lines));
    }

    public function test_the_report_never_prints_a_commenter_value(): void
    {
        $source = $this->fixture();
        (new BlogImporter($source))->import();
        BlogComment::where('legacy_id', 1)->update(['author_email' => 'other@example.test']);

        $report = (new BlogReconciler($source))->run();

        $text = implode("\n", $report->lines);
        $this->assertFalse($report->ok);
        $this->assertStringContainsString('blog_comments.author_email: рядків збігається байт-у-байт (LIKE BINARY): legacy=3 app=2', $text);
        $this->assertStringNotContainsString('example.test', $text);
        $this->assertStringNotContainsString('Ім’я', $text);
    }
}
