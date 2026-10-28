<?php

namespace Tests\Feature\Sites;

use App\Modules\Content\Models\Blog;
use App\Modules\Content\Models\BlogComment;
use App\Modules\Content\Models\BlogPost;
use App\Modules\Seo\Baseline\PageSnapshot;
use App\Modules\Seo\Baseline\Snapshot;
use App\Modules\Sites\Parity\SnapshotParity;
use App\Modules\Sites\Seo\BlogPostMeta;
use App\Modules\Sites\Support\BlogAddresses;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-320: the two blogs of the rental storefront. The language is the route's (`/news/` is Russian and
 * has no `/ru/`), the addresses are held against the production snapshot of 2026-09-22 - the sixteen
 * blog addresses in it are read from the file, not typed in - and the three posts the snapshot has
 * and the dump of 2026-09-14 lacks stay 404 (older data, not code).
 */
class BlogPageTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    private const SNAPSHOT = 'docs/seo/prokat.mandrivnyk.kiev.ua-2026-09-22.json';

    private const RU = 'ekipirovochnyy-tsentr-mandrivnyk';

    private const UK = 'turistichniy-prokat-mandrivnyk';

    /** In the snapshot, absent from the dump of 2026-09-14 (P-313). */
    private const NOT_IN_THE_DUMP = [
        '/news/chto-vzyat-v-zimniy-pokhod-v-karpaty-spisok-snaryazheniya/',
        '/turistichniy-prokat-mandrivnyk/shcho-vzyati-v-zimoviy-pokhid-u-karpati-spisok-sporyadzhennya/',
        '/turistichniy-prokat-mandrivnyk/yak-pidibrati-bigovi-lizhi-ta-palitsi-za-zrostom/',
    ];

    /** In the dump (published) and absent from the snapshot: P-313, legacy_id 7. */
    private const NOT_IN_THE_SNAPSHOT = '/turistichniy-prokat-mandrivnyk/pdgotovka-do-zimovogo-pokhodu-v-karpati-dealniy-gd-dlya-amatorv/';

    private Snapshot $snapshot;

    protected function setUp(): void
    {
        parent::setUp();

        $this->snapshot = Snapshot::fromJson((string) file_get_contents(base_path(self::SNAPSHOT)));
    }

    /** @return array{ru: Blog, uk: Blog} */
    private function blogs(): array
    {
        return [
            'ru' => Blog::create(['locale' => 'ru', 'slug' => self::RU, 'name' => 'Туристический прокат Mandrivnyk', 'status' => 'public', 'sort' => 0]),
            'uk' => Blog::create(['locale' => 'uk', 'slug' => self::UK, 'name' => 'Туристичний прокат Mandrivnyk', 'status' => 'public', 'sort' => 1]),
        ];
    }

    private function makePost(Blog $blog, string $slug, string $title = 'T', string $body = '<p>text</p>', string $status = 'published', ?string $metaTitle = null, ?string $metaDescription = null, string $at = '2024-02-18 14:35:29'): BlogPost
    {
        return $blog->posts()->create([
            'slug' => $slug, 'title' => $title, 'status' => $status, 'published_at' => $at, 'body' => $body,
            'meta_title' => $metaTitle, 'meta_description' => $metaDescription,
        ]);
    }

    /**
     * The snapshot's blog pages: path => record, the posts with their titles.
     *
     * @return array<string, PageSnapshot>
     */
    private function snapshotBlog(): array
    {
        $found = [];
        foreach ($this->snapshot->pages as $page) {
            $path = substr($page->url, strlen('https://prokat.mandrivnyk.kiev.ua'));
            if (preg_match('~^/(news|'.self::UK.')/~', $path) === 1) {
                $found[$path] = $page;
            }
        }

        return $found;
    }

    /** Seeds the dump's twelve posts as the snapshot names them: 13 snapshot posts minus the 3 it has and the dump lacks, plus the 1 the dump has alone. */
    private function seedLikeTheDump(): void
    {
        $blogs = $this->blogs();
        foreach ($this->snapshotBlog() as $path => $record) {
            $parts = explode('/', trim($path, '/'));
            if (count($parts) === 1 || in_array($path, self::NOT_IN_THE_DUMP, true)) {
                continue;
            }
            $this->makePost($blogs[$parts[0] === 'news' ? 'ru' : 'uk'], rawurldecode($parts[1]), (string) $record->h1, '<p>text of '.$parts[1].'</p>');
        }
        $this->makePost($blogs['uk'], rawurldecode(basename(self::NOT_IN_THE_SNAPSHOT)), 'Підготовка', '<p>only ours</p>');
    }

    public function test_the_snapshot_holds_the_numbers_the_card_relies_on(): void
    {
        $blog = $this->snapshotBlog();

        $this->assertCount(16, $blog);
        $this->assertCount(14, array_filter(array_keys($blog), fn ($p) => count(explode('/', trim($p, '/'))) === 2));
        $this->assertSame([], array_filter($blog, fn ($r) => $r->status !== 200), 'all sixteen answer 200');
        $this->assertSame([], array_filter(array_keys($blog), fn ($p) => str_starts_with($p, '/ru/')), 'not one blog address has the /ru/ prefix');
    }

    public function test_thirteen_addresses_answer_200_each_in_its_own_language_and_the_three_stay_404(): void
    {
        $this->seedLikeTheDump();
        $opened = ['ru' => 0, 'uk' => 0];
        $notFound = [];

        foreach ($this->snapshotBlog() as $path => $record) {
            $response = $this->get($this->at($path));
            if (in_array($path, self::NOT_IN_THE_DUMP, true)) {
                $response->assertNotFound();
                $notFound[] = $path;

                continue;
            }
            $locale = str_starts_with($path, '/news/') ? 'ru' : 'uk';
            $response->assertOk()->assertSee('<html lang="'.$locale.'">', false);
            $response->assertSee('<link rel="canonical" href="'.str_replace('https://prokat.mandrivnyk.kiev.ua', 'http://'.config('sites.prokat.host'), $record->canonical).'">', false)->assertSee('<h1>', false);
            $opened[$locale]++;
        }

        $this->assertSame(['ru' => 7, 'uk' => 6], $opened, 'ru: 1 index + 6 posts; uk: 1 index + 5 posts');
        $this->assertSame(self::NOT_IN_THE_DUMP, $notFound);
        $this->assertSame(13, array_sum($opened));
    }

    public function test_the_blog_has_no_russian_prefix_and_no_cross_language_address(): void
    {
        $this->seedLikeTheDump();

        // Nothing is SERVED under /ru/: since P-318 these old addresses answer 301 to the blog without the prefix
        // (RetiredBlogAddressesTest), where they were a 404 before; the 301 is asserted so the page is still not served here.
        $this->get($this->at('/ru/news/'))->assertStatus(301)->assertRedirect($this->at('/news/'));
        $this->get($this->at('/ru/'.self::UK.'/'))->assertStatus(301)->assertRedirect($this->at('/news/'));
        $this->get($this->at('/ru/news/kak-podobrat-razmer-begovykh-lyzh-i-palok/'))->assertStatus(301)->assertRedirect($this->at('/news/kak-podobrat-razmer-begovykh-lyzh-i-palok/'));
        // A post is found in the blog of the route's language only.
        $this->get($this->at('/news/yak-pidibrati-bigovi-lizhi-ta-palitsi-za-zrostom/'))->assertNotFound();
        $this->get($this->at('/'.self::UK.'/kak-podobrat-razmer-begovykh-lyzh-i-palok/'))->assertNotFound();
    }

    public function test_the_index_lists_the_posts_newest_first_and_prints_the_pair_of_indexes_as_hreflang(): void
    {
        $blogs = $this->blogs();
        $this->makePost($blogs['ru'], 'old', 'Old one', at: '2021-01-14 15:06:00');
        $this->makePost($blogs['ru'], 'new', 'New one', at: '2026-08-16 20:42:53');
        $this->makePost($blogs['ru'], 'draft', 'Draft one', status: 'draft');

        $body = $this->get($this->at('/news/'))->assertOk()->getContent();

        $this->assertLessThan(strpos($body, 'Old one'), strpos($body, 'New one'));
        $this->assertStringNotContainsString('Draft one', $body);
        $this->assertStringContainsString('<a href="/news/new/">New one</a>', $body);
        $this->assertStringContainsString('16 августа 2026', $body, 'the date is in the language of the blog');
        $this->assertSame(1, substr_count($body, '<h1'), 'the blog title is the only h1');
        foreach (['ru' => '/news/', 'uk' => '/'.self::UK.'/', 'x-default' => '/'.self::UK.'/'] as $lang => $path) {
            $this->assertStringContainsString('<link rel="alternate" hreflang="'.$lang.'" href="http://'.config('sites.prokat.host').$path.'">', $body);
        }
        $this->assertStringContainsString('<title>Блог Mandrivnyk — походы, маршруты и снаряжение</title>', $body);
    }

    public function test_a_post_prints_no_hreflang_no_comments_and_no_form(): void
    {
        $blogs = $this->blogs();
        $post = $this->makePost($blogs['uk'], 'a-post', 'A post');
        // Legacy's ten comments are all `deleted`; even an approved row is not on the page: nothing is listed or taken.
        BlogComment::create(['blog_post_id' => $post->id, 'status' => 'approved', 'body' => 'COMMENT-BODY', 'posted_at' => '2024-02-19 10:00:00', 'author_name' => 'COMMENTER-NAME']);
        BlogComment::create(['blog_post_id' => $post->id, 'status' => 'deleted', 'body' => 'DELETED-BODY', 'posted_at' => '2024-02-19 10:00:00']);
        $post->update(['comments_allowed' => true]);

        $response = $this->get($this->at('/'.self::UK.'/a-post/'))->assertOk();
        $body = $response->getContent();

        $this->assertStringNotContainsString('hreflang="', $body);
        $this->assertStringNotContainsString('COMMENT-BODY', $body);
        $this->assertStringNotContainsString('COMMENTER-NAME', $body);
        $this->assertStringNotContainsString('DELETED-BODY', $body);
        // P-453: the header of EVERY page now holds the search form, so "no form at all" became "no form but that one": the post takes
        // nothing from a reader (no comment form, no textarea, no POST), and the only <form> is the search, a GET to /search/.
        $this->assertSame(1, substr_count($body, '<form'));
        $this->assertStringContainsString('<form class="site-search" role="search" method="get" action="/search/">', $body);
        $this->assertStringNotContainsString('<textarea', $body);
        $this->post_forbids('/'.self::UK.'/a-post/');
        $this->assertStringContainsString('<link rel="canonical" href="http://'.config('sites.prokat.host').'/'.self::UK.'/a-post/">', $body);
    }

    /** Nothing can be sent to a blog address: the routes are GET only. */
    private function post_forbids(string $path): void
    {
        $this->post($this->at($path))->assertStatus(405);
    }

    public function test_a_slug_is_matched_byte_for_byte_and_another_spelling_is_301_to_the_stored_one(): void
    {
        $blogs = $this->blogs();
        $this->makePost($blogs['ru'], 'chto-delat-v-gory-');
        $this->makePost($blogs['ru'], 'Mixed-Case');

        $this->get($this->at('/news/chto-delat-v-gory-/'))->assertOk();
        $this->get($this->at('/news/Mixed-Case/'))->assertOk();
        $this->get($this->at('/news/mixed-case/?utm=1'))->assertStatus(301)->assertRedirect('http://'.config('sites.prokat.host').'/news/Mixed-Case/?utm=1');
        $this->get($this->at('/news/MIXED-CASE/'))->assertStatus(301)->assertRedirect('http://'.config('sites.prokat.host').'/news/Mixed-Case/');
        $this->get($this->at('/news/chto-delat-v-gory/'))->assertNotFound();
    }

    public function test_the_retired_slug_of_the_renamed_post_is_one_301_to_the_new_one_and_nothing_else_moves(): void
    {
        $blogs = $this->blogs();
        $new = 'shcho-vzyati-v-zimoviy-pokhid-u-karpati-spisok-sporyadzhennya';
        $old = 'pdgotovka-do-zimovogo-pokhodu-v-karpati-dealniy-gd-dlya-amatorv';
        $draft = $this->makePost($blogs['uk'], $new, status: 'draft');

        $this->get($this->at('/turistichniy-prokat-mandrivnyk/'.$old.'/'))->assertNotFound();

        $draft->update(['status' => 'published']);
        $this->get($this->at('/turistichniy-prokat-mandrivnyk/'.$old.'/?utm=1'))
            ->assertStatus(301)
            ->assertRedirect('http://'.config('sites.prokat.host').'/turistichniy-prokat-mandrivnyk/'.$new.'/?utm=1');
        $this->get($this->at('/turistichniy-prokat-mandrivnyk/'.$new.'/'))->assertOk();

        // The list is per language: the same slug in the Russian blog is no retired form, and no other slug is.
        $this->get($this->at('/news/'.$old.'/'))->assertNotFound();
        $this->get($this->at('/turistichniy-prokat-mandrivnyk/'.$old.'-x/'))->assertNotFound();
    }

    public function test_a_draft_a_private_blog_and_an_unknown_post_answer_404_and_the_index_of_a_missing_blog_too(): void
    {
        $blogs = $this->blogs();
        $this->makePost($blogs['ru'], 'hidden', status: 'draft');
        $this->makePost($blogs['ru'], 'scheduled', status: 'scheduled');
        $blogs['uk']->update(['status' => 'private']);
        $this->makePost($blogs['uk'], 'in-a-private-blog');

        $this->get($this->at('/news/hidden/'))->assertNotFound();
        $this->get($this->at('/news/scheduled/'))->assertNotFound();
        $this->get($this->at('/news/nothing/'))->assertNotFound();
        $this->get($this->at('/'.self::UK.'/'))->assertNotFound();
        $this->get($this->at('/'.self::UK.'/in-a-private-blog/'))->assertNotFound();
    }

    public function test_the_text_is_printed_as_stored_and_an_inner_h1_becomes_h2(): void
    {
        $blogs = $this->blogs();
        $raw = '<h1 class="x">Inner</h1><p>a &amp; b <b>bold</b></p><script>var a = 1;</script>';
        $this->makePost($blogs['ru'], 'p', 'Post title', $raw);

        $body = $this->get($this->at('/news/p/'))->assertOk()->getContent();

        $this->assertStringContainsString('<h2 class="x">Inner</h2><p>a &amp; b <b>bold</b></p><script>var a = 1;</script>', $body);
        $this->assertSame(1, substr_count($body, '<h1'));
        $this->assertStringContainsString('<h1>Post title</h1>', $body);
    }

    public function test_the_title_is_its_own_or_the_post_title_and_the_description_its_own_or_made_of_the_text(): void
    {
        $blogs = $this->blogs();
        $this->makePost($blogs['ru'], 'own', 'Post title', '<p>Body text</p>', metaTitle: 'Own title', metaDescription: ' Own description ');
        $this->makePost($blogs['ru'], 'bare', 'Post title', '<p>Body &amp; <b>text</b></p><style>x{}</style><script>y</script>', metaTitle: '', metaDescription: '');

        $own = $this->get($this->at('/news/own/'))->assertOk()->getContent();
        $this->assertStringContainsString('<title>Own title</title>', $own);
        $this->assertStringContainsString('<meta name="description" content="Own description">', $own);

        $bare = $this->get($this->at('/news/bare/'))->assertOk()->getContent();
        $this->assertStringContainsString('<title>Post title</title>', $bare);
        $this->assertStringContainsString('<meta name="description" content="Body &amp; text">', $bare);
    }

    public function test_the_rule_of_the_description_made_of_the_text(): void
    {
        $short = BlogPostMeta::for('T', null, null, '<p>One   two</p>', null);
        $this->assertSame('One two', $short['description']);

        // 155 characters or fewer: as it is, no full stop added.
        $this->assertSame(str_repeat('a', 155), BlogPostMeta::for('T', null, null, str_repeat('a', 155), null)['description']);

        // Longer, with a space past character 110: cut there, the trailing punctuation goes, a full stop ends it.
        $words = str_repeat('word ', 40);
        $this->assertSame(str_repeat('word ', 30).'word.', BlogPostMeta::for('T', null, null, $words, null)['description']);

        // Longer with no space past 110: cut hard at 155.
        $this->assertSame(str_repeat('b', 155).'.', BlogPostMeta::for('T', null, null, str_repeat('b', 200), null)['description']);

        // The text before the cut wins over the whole text.
        $this->assertSame('Before', BlogPostMeta::for('T', null, null, '<p>The whole</p>', '<p>Before</p>')['description']);

        // '0' is empty for PHP: the title falls back, the description is made.
        $this->assertSame('T', BlogPostMeta::for('T', '0', null, 'x', null)['title']);
    }

    public function test_the_blog_pages_stay_get_only_and_carry_no_session_cookie(): void
    {
        $blogs = $this->blogs();
        $this->makePost($blogs['ru'], 'p');

        foreach (['/news/', '/news/p/'] as $path) {
            $response = $this->get($this->at($path))->assertOk();
            $this->assertSame([], $response->headers->getCookies(), "{$path} sets no cookie");
        }
    }

    public function test_the_parity_of_the_blog_thirteen_compared_three_unanswered_one_extra(): void
    {
        $this->seedLikeTheDump();
        $root = 'http://'.config('sites.prokat.host');
        $fetch = function (string $path): array {
            $response = $this->get($this->at($path));

            return ['status' => $response->getStatusCode(), 'location' => $response->headers->get('Location'), 'body' => (string) $response->getContent()];
        };

        // Only the sixteen blog addresses: the rest of the snapshot is not under test here.
        $blog = $this->snapshotBlog();
        $only = new Snapshot($this->snapshot->sourceUrl, $this->snapshot->capturedAt, null, array_values($blog));
        $result = (new SnapshotParity($fetch))->run($only, $root, served: BlogAddresses::served());

        $this->assertSame(16, $result->total);
        $this->assertSame(13, $result->checked, 'thirteen are compared');
        $this->assertSame(self::NOT_IN_THE_DUMP, $result->unanswered, 'three stay unanswered, named');
        $this->assertSame([self::NOT_IN_THE_SNAPSHOT], $result->extra, 'one is ours and not in the snapshot');

        // What differs is the hreflang of the posts, nothing else: the pair of posts is not in our data (P-313),
        // so a post prints none while the snapshot has the pair on 9 of the 11 answered posts.
        $fields = [];
        foreach ($result->mismatches as $mismatch) {
            $fields[$mismatch['url']] = array_keys($mismatch['fields']);
        }
        $this->assertSame(['hreflang'], array_values(array_unique(array_merge(...array_values($fields)))));
        $this->assertCount(9, $fields);
        $this->assertSame([], array_filter(array_keys($fields), fn ($u) => substr_count(trim(substr($u, 33), '/'), '/') === 0), 'no index is among them');
    }
}
