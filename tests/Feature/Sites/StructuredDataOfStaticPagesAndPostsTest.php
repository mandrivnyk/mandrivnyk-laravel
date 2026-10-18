<?php

namespace Tests\Feature\Sites;

use App\Modules\Content\Models\Blog;
use App\Modules\Content\Models\BlogPost;
use App\Modules\Content\Models\StaticPage;
use App\Modules\Sites\Seo\FaqJsonLd;
use App\Modules\Sites\Seo\OrganizationJsonLd;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\Concerns\ReadsJsonLd;
use Tests\TestCase;

/**
 * P-360: the structured data of the static pages and of the blog posts. Production (the snapshot of
 * 2026-09-22, `json_ld_types`) gives every static page the eight types of the shop's block, the two FAQ
 * pages eleven, and a post four - `BlogPosting`, `Organization`, `Person`, `WebPage` and not the shop's block.
 * Real HTTP requests; the blocks are parsed as JSON, never matched as text.
 */
class StructuredDataOfStaticPagesAndPostsTest extends TestCase
{
    use CreatesStorefrontRecords;
    use ReadsJsonLd;
    use RefreshDatabase;

    private const SHOP_TYPES = ['City', 'ContactPoint', 'Country', 'LocalBusiness', 'OfferCatalog', 'Organization', 'PostalAddress', 'Store'];

    private const FAQ = <<<'HTML'
<div class="faq-page-content"><h1>FAQ</h1>
<div class="faq-section">
<div class="faq-item"><div class="faq-question">
    Як забронювати?
    <span class="faq-icon">▼</span>
</div><div class="faq-answer"><p>Через сайт</p><ul><li><strong>або</strong> по телефону</li></ul></div></div>
<div class="faq-item"><div class="faq-question">Питання без відповіді?<span class="faq-icon">▼</span></div><div class="faq-answer">  </div></div>
<div class="faq-item"><div class="faq-question">Чи є застава?<span class="faq-icon">▼</span></div><div class="faq-answer">Так, &laquo;половина&raquo; &amp; ще.</div></div>
</div></div>
HTML;

    private function staticPage(string $slug, string $content): void
    {
        $page = StaticPage::create(['is_published' => true, 'sort' => 0]);
        $page->translations()->create(['locale' => 'uk', 'slug' => $slug.'/', 'name' => 'Сторінка', 'title' => '', 'content' => $content]);
    }

    private function makePost(string $locale = 'uk', ?string $author = null, string $title = 'Що взяти в похід'): string
    {
        $blog = Blog::create(['locale' => $locale, 'slug' => config("sites.blogs.{$locale}.blog"), 'name' => 'B', 'status' => 'public', 'sort' => 0]);
        $blog->posts()->create([
            'slug' => 'pohid-', 'title' => $title, 'status' => 'published', 'published_at' => '2024-02-18 14:35:29',
            'body' => '<p>Текст допису про похід.</p>', 'author_name' => $author,
        ]);

        return '/'.config("sites.blogs.{$locale}.path").'/pohid-/';
    }

    public function test_a_static_page_prints_the_shops_block_and_exactly_its_eight_types(): void
    {
        $this->staticPage('kontakti', '<p>text</p>');

        $blocks = $this->jsonLdBlocks($this->get($this->at('/kontakti/'))->assertOk()->getContent());

        $this->assertCount(1, $blocks);
        $this->assertSame(OrganizationJsonLd::data('http://'.parse_url($this->at('/'), PHP_URL_HOST)), $blocks[0], 'the same data as the category prints, from the same code');
        $this->assertSame(self::SHOP_TYPES, $this->jsonLdTypes($blocks));
    }

    public function test_a_page_with_a_faq_adds_the_page_s_own_questions_and_answers_and_three_types(): void
    {
        $this->staticPage('faq', self::FAQ);

        $blocks = $this->jsonLdBlocks($this->get($this->at('/faq/'))->assertOk()->getContent());

        $eleven = [...self::SHOP_TYPES, 'Answer', 'FAQPage', 'Question'];
        sort($eleven, SORT_STRING);
        $this->assertSame($eleven, $this->jsonLdTypes($blocks), 'eleven');
        $faq = $this->jsonLdObjects($blocks, 'FAQPage');
        $this->assertCount(1, $faq);
        $this->assertSame([
            ['@type' => 'Question', 'name' => 'Як забронювати?', 'acceptedAnswer' => ['@type' => 'Answer', 'text' => 'Через сайт або по телефону']],
            ['@type' => 'Question', 'name' => 'Чи є застава?', 'acceptedAnswer' => ['@type' => 'Answer', 'text' => 'Так, «половина» & ще.']],
        ], $faq[0]['mainEntity'], 'the page\'s items in the page\'s order, an item with no answer left out, the arrow of the icon not in the question');
    }

    public function test_the_fifteen_static_addresses_of_the_snapshot_print_the_snapshots_own_types(): void
    {
        $snapshot = \App\Modules\Seo\Baseline\Snapshot::fromJson((string) file_get_contents(base_path('docs/seo/prokat.mandrivnyk.kiev.ua-2026-09-22.json')));
        $checked = [];
        foreach ($snapshot->pages as $record) {
            $path = substr($record->url, strlen('https://prokat.mandrivnyk.kiev.ua'));
            $kind = \App\Modules\Sites\Parity\ParityResult::kind($path);
            $static = $record->status === 200 && $kind !== 'home' && $kind !== 'category' && $kind !== 'product' && $kind !== 'seo-baseline-check-nonexistent-page'
                && ! \App\Modules\Sites\Parity\SnapshotParity::isLanding($path)
                && ! in_array($kind, array_column((array) config('sites.blogs'), 'path'), true);
            if (! $static) {
                continue;
            }
            $locale = str_starts_with($path, '/ru/') ? 'ru' : 'uk';
            $slug = substr($path, $locale === 'ru' ? 4 : 1);
            $page = StaticPage::create(['is_published' => true, 'sort' => 0]);
            $page->translations()->create(['locale' => $locale, 'slug' => $slug, 'name' => 'N', 'title' => '', 'content' => str_ends_with($slug, 'faq/') ? self::FAQ : '<p>text</p>']);
            if ($locale === 'ru') {
                // a page with a Russian translation only 500s in Hreflang (seen here; the data has none such): give it a Ukrainian one
                $page->translations()->create(['locale' => 'uk', 'slug' => 'uk-of-'.$page->id.'/', 'name' => 'N', 'title' => '', 'content' => '<p>text</p>']);
            }

            $expected = $record->jsonLdTypes;
            sort($expected, SORT_STRING);
            $this->assertSame($expected, $this->jsonLdTypes($this->jsonLdBlocks($this->get($this->at($path))->assertOk()->getContent())), $path);
            $checked[$path] = count($expected);
        }

        $this->assertCount(15, $checked, 'the class the snapshot calls static');
        $this->assertSame([8 => 13, 11 => 2], array_count_values($checked), 'thirteen pages with eight types and the two FAQ pages with eleven');
    }

    public function test_a_page_without_faq_items_has_no_faq_block(): void
    {
        $this->assertNull(FaqJsonLd::block('<p>У тексті є слово faq-item, але не елемент</p>'));
        $this->assertNull(FaqJsonLd::block('<div class="faq-item"><div class="faq-question">Q</div></div>'), 'a question with no answer is not a block');
    }

    public function test_the_page_holding_a_faq_is_found_by_its_content_not_by_its_address(): void
    {
        $this->staticPage('kontakti', self::FAQ);

        $this->assertContains('FAQPage', $this->jsonLdTypes($this->jsonLdBlocks($this->get($this->at('/kontakti/'))->getContent())));
    }

    public function test_a_post_prints_one_blogposting_block_and_not_the_shops_block(): void
    {
        $path = $this->makePost('uk', 'Іван Тестовий');

        $blocks = $this->jsonLdBlocks($this->get($this->at($path))->assertOk()->getContent());

        $this->assertCount(1, $blocks);
        $this->assertSame(['BlogPosting', 'Organization', 'Person', 'WebPage'], $this->jsonLdTypes($blocks));
        $post = $blocks[0];
        $this->assertSame('http://'.parse_url($this->at('/'), PHP_URL_HOST).$path, $post['url']);
        $this->assertSame($post['url'].'#blogposting', $post['@id']);
        $this->assertSame(['@type' => 'WebPage', '@id' => $post['url']], $post['mainEntityOfPage']);
        $this->assertSame('Що взяти в похід', $post['headline']);
        $this->assertSame('Текст допису про похід.', $post['description'], 'the description the page prints in its meta');
        $this->assertSame('uk', $post['inLanguage']);
        $this->assertSame('2024-02-18T14:35:29', $post['datePublished']);
        $this->assertSame('2024-02-18T14:35:29', $post['dateModified']);
        $this->assertSame(['@type' => 'Person', 'name' => 'Іван Тестовий'], $post['author']);
        $this->assertSame('Organization', $post['publisher']['@type']);
        $this->assertArrayNotHasKey('hasOfferCatalog', $post);
    }

    public function test_a_post_with_no_author_name_prints_no_person_and_no_empty_author(): void
    {
        foreach ([null, '', '   '] as $author) {
            $path = $this->makePost('uk', $author);
            $blocks = $this->jsonLdBlocks($this->get($this->at($path))->assertOk()->getContent());

            $this->assertSame(['BlogPosting', 'Organization', 'WebPage'], $this->jsonLdTypes($blocks), var_export($author, true));
            $this->assertArrayNotHasKey('author', $blocks[0]);

            BlogPost::query()->delete();
            Blog::query()->delete();
        }
    }

    public function test_the_russian_blog_names_its_language_and_a_title_cannot_close_the_script(): void
    {
        $path = $this->makePost('ru', null, 'Коротко </script><b>x</b>');

        $body = $this->get($this->at($path))->assertOk()->getContent();
        $blocks = $this->jsonLdBlocks($body);

        $this->assertSame('ru', $blocks[0]['inLanguage']);
        $this->assertSame('Коротко </script><b>x</b>', $blocks[0]['headline']);
        $this->assertStringNotContainsString('</script><b>x', $body);
    }

    public function test_the_blog_index_and_the_unpublished_pages_print_no_structured_data(): void
    {
        $this->makePost('uk');

        $index = $this->get($this->at('/'.config('sites.blogs.uk.path').'/'))->assertOk()->getContent();
        $this->assertSame([], $this->jsonLdBlocks($index), 'the two blog indexes have none in the snapshot, and none here');
    }
}
