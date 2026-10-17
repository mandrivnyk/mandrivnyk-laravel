<?php

namespace Tests\Feature\Sites;

use App\Modules\Content\Models\Blog;
use App\Modules\Content\Models\BlogPost;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-328: the pair of a blog post is read from the post's own `blog_post_params`, never made from a slug.
 * A post with no pair, or with a pair that does not hold, prints no `hreflang` and its language switch
 * holds its own language only.
 */
class BlogPostPairTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    private const UK = 'turistichniy-prokat-mandrivnyk';

    /** Slugs that no rule could turn into one another. */
    private const UK_SLUG = 'yak-pidibrati-bigovi-lizhi-ta-palitsi-za-zrostom';

    private const RU_SLUG = 'kak-podobrat-razmer-begovykh-lyzh-i-palok';

    /** @var array{ru: Blog, uk: Blog} */
    private array $blogs;

    protected function setUp(): void
    {
        parent::setUp();

        $this->blogs = [
            'ru' => Blog::create(['locale' => 'ru', 'slug' => 'ekipirovochnyy-tsentr-mandrivnyk', 'name' => 'Блог', 'status' => 'public', 'sort' => 0]),
            'uk' => Blog::create(['locale' => 'uk', 'slug' => self::UK, 'name' => 'Блог', 'status' => 'public', 'sort' => 1]),
        ];
    }

    private function makePost(string $locale, string $slug, string $status = 'published'): BlogPost
    {
        return $this->blogs[$locale]->posts()->create([
            'slug' => $slug, 'title' => 'T '.$slug, 'status' => $status, 'published_at' => '2024-02-18 14:35:29', 'body' => '<p>text</p>',
        ]);
    }

    /** @param array<string, string> $params */
    private function params(BlogPost $post, array $params): void
    {
        foreach ($params as $name => $value) {
            $post->params()->create(['name' => $name, 'value' => $value]);
        }
    }

    private function pairNamed(?string $uk = null, ?string $ru = null): array
    {
        return [
            'seo_hreflang_uk' => $uk ?? '/'.self::UK.'/'.self::UK_SLUG.'/',
            'seo_hreflang_ru' => $ru ?? '/news/'.self::RU_SLUG.'/',
        ];
    }

    /** @return list<string> the `<link rel="alternate">` lines of the page */
    private function alternates(string $body): array
    {
        preg_match_all('~<link rel="alternate" hreflang="([^"]+)" href="([^"]+)">~', $body, $m, PREG_SET_ORDER);

        return array_map(fn ($x) => "{$x[1]} {$x[2]}", $m);
    }

    private function switchLinks(string $body): array
    {
        preg_match_all('~<a href="([^"]+)" hreflang="([^"]+)">~', $body, $m, PREG_SET_ORDER);

        return array_map(fn ($x) => "{$x[2]} {$x[1]}", $m);
    }

    public function test_two_posts_that_name_each_other_print_the_set_and_the_switch_leads_to_the_pair(): void
    {
        $uk = $this->makePost('uk', self::UK_SLUG);
        $ru = $this->makePost('ru', self::RU_SLUG);
        $this->params($uk, $this->pairNamed());
        $this->params($ru, $this->pairNamed());
        $host = 'http://'.config('sites.prokat.host');

        $set = [
            'ru '.$host.'/news/'.self::RU_SLUG.'/',
            'uk '.$host.'/'.self::UK.'/'.self::UK_SLUG.'/',
            'x-default '.$host.'/'.self::UK.'/'.self::UK_SLUG.'/',
        ];

        $ukBody = $this->get($this->at('/'.self::UK.'/'.self::UK_SLUG.'/'))->assertOk()->getContent();
        $ruBody = $this->get($this->at('/news/'.self::RU_SLUG.'/'))->assertOk()->getContent();

        $this->assertEqualsCanonicalizing($set, $this->alternates($ukBody));
        $this->assertEqualsCanonicalizing($set, $this->alternates($ruBody), 'the same set from both sides');
        $this->assertSame(['ru '.$host.'/news/'.self::RU_SLUG.'/'], $this->switchLinks($ukBody), 'the switch of the Ukrainian post leads to the Russian post, not to the index');
        $this->assertSame(['uk '.$host.'/'.self::UK.'/'.self::UK_SLUG.'/'], $this->switchLinks($ruBody));
        $this->assertStringContainsString('<link rel="canonical" href="'.$host.'/'.self::UK.'/'.self::UK_SLUG.'/">', $ukBody);
    }

    public function test_the_pair_is_taken_from_the_data_not_from_the_slugs(): void
    {
        // The data names a post whose slug has nothing in common with this one; the slug-alike post is NOT the pair.
        $uk = $this->makePost('uk', self::UK_SLUG);
        $this->makePost('ru', self::UK_SLUG);
        $this->makePost('ru', self::RU_SLUG);
        $this->params($uk, $this->pairNamed());

        $body = $this->get($this->at('/'.self::UK.'/'.self::UK_SLUG.'/'))->assertOk()->getContent();

        $this->assertStringContainsString('hreflang="ru" href="http://'.config('sites.prokat.host').'/news/'.self::RU_SLUG.'/"', $body);
        $this->assertStringNotContainsString('/news/'.self::UK_SLUG.'/', $body);
    }

    public function test_a_post_without_a_pair_prints_none_and_nothing_stands_in_its_place(): void
    {
        $this->makePost('uk', self::UK_SLUG);
        $this->makePost('ru', self::RU_SLUG);

        $body = $this->get($this->at('/'.self::UK.'/'.self::UK_SLUG.'/'))->assertOk()->getContent();

        $this->assertSame([], $this->alternates($body));
        $this->assertSame([], $this->switchLinks($body), 'its own language only: not the index of the other blog');
        $this->assertStringNotContainsString('/news/', $body);
        $this->assertStringNotContainsString('hreflang="', $body);
    }

    public function test_the_pair_that_vanishes_from_the_data_vanishes_from_the_page(): void
    {
        $uk = $this->makePost('uk', self::UK_SLUG);
        $this->makePost('ru', self::RU_SLUG);
        $this->params($uk, $this->pairNamed());
        $path = '/'.self::UK.'/'.self::UK_SLUG.'/';

        $this->assertCount(3, $this->alternates($this->get($this->at($path))->getContent()));

        $uk->params()->where('name', 'seo_hreflang_ru')->delete();

        $this->assertSame([], $this->alternates($this->get($this->at($path))->getContent()), 'half a pair is no pair (legacy head.html needs both)');
    }

    public function test_a_pair_that_does_not_hold_is_no_pair(): void
    {
        $uk = $this->makePost('uk', self::UK_SLUG);
        $path = '/'.self::UK.'/'.self::UK_SLUG.'/';

        $this->params($uk, $this->pairNamed());
        $this->assertSame([], $this->alternates($this->get($this->at($path))->getContent()), 'the other post is not in our data');

        $this->makePost('ru', self::RU_SLUG, 'draft');
        $this->assertSame([], $this->alternates($this->get($this->at($path))->getContent()), 'the other post is not published');

        $uk->params()->delete();
        $this->params($uk, $this->pairNamed(uk: '/'.self::UK.'/another-post/'));
        $this->assertSame([], $this->alternates($this->get($this->at($path))->getContent()), 'the pair does not name this post in its own language');

        $uk->params()->delete();
        $this->params($uk, $this->pairNamed(ru: '/'.self::UK.'/'.self::RU_SLUG.'/'));
        $this->assertSame([], $this->alternates($this->get($this->at($path))->getContent()), 'the address given for the other language is not in the other blog');

        $uk->params()->delete();
        $this->params($uk, $this->pairNamed(ru: ''));
        $this->assertSame([], $this->alternates($this->get($this->at($path))->getContent()), 'an empty value is no value');
    }

    public function test_the_other_keys_are_data_and_print_nothing(): void
    {
        $uk = $this->makePost('uk', self::UK_SLUG);
        $this->params($uk, [
            'seo_category_url' => '/category/prokat-begovykh-lyzh-Kiev/', 'seo_category_title' => 'Прокат бігових лиж', 'seo_product_ids' => '457,455,228,227',
        ]);

        $body = $this->get($this->at('/'.self::UK.'/'.self::UK_SLUG.'/'))->assertOk()->getContent();

        $this->assertSame([], $this->alternates($body));
        $this->assertStringNotContainsString('prokat-begovykh-lyzh', $body);
        $this->assertStringNotContainsString('457,455', $body);
    }
}
