<?php

namespace Tests\Feature\Sites;

use App\Modules\Content\Models\Blog;
use App\Modules\Content\Models\BlogPost;
use App\Modules\Content\Models\StaticPage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-336: `/sitemap.xml` and `/robots.txt` of the rental storefront, over real HTTP requests. The list is built from our
 * data: it holds the addresses that answer 200 and nothing else - not a redirect, not a hidden page, not a category
 * whose parent is hidden.
 */
class SitemapTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    private const UK = 'turistichniy-prokat-mandrivnyk';

    private const UK_SLUG = 'yak-pidibrati-lizhi';

    private const RU_SLUG = 'kak-podobrat-lyzhi';

    private function seed200(): void
    {
        $this->category('tents');
        $off = $this->category('off', active: false);
        $this->category('inside-off')->update(['parent_id' => $off->id]);
        $this->category('prokat-ledorubov-Kiev');
        $this->product('p-one');
        $this->product('p-hidden', published: false);

        $this->page('kontakti/', 'contact/');
        $this->page('privacy-policy/', null);
        $this->page('sposobi-oplati/', 'sposoby-oplaty/', published: false);

        $blogs = [
            'ru' => Blog::create(['locale' => 'ru', 'slug' => 'ekipirovochnyy-tsentr-mandrivnyk', 'name' => 'Блог', 'status' => 'public', 'sort' => 0]),
            'uk' => Blog::create(['locale' => 'uk', 'slug' => self::UK, 'name' => 'Блог', 'status' => 'public', 'sort' => 1]),
        ];
        $post = fn (string $locale, string $slug, string $status = 'published'): BlogPost => $blogs[$locale]->posts()->create([
            'slug' => $slug, 'title' => 'T '.$slug, 'status' => $status, 'published_at' => '2024-02-18 14:35:29', 'body' => '<p>text</p>',
        ]);
        $uk = $post('uk', self::UK_SLUG);
        $ru = $post('ru', self::RU_SLUG);
        $post('uk', 'alone');
        $post('uk', 'a-draft', 'draft');
        foreach ([$uk, $ru] as $each) {
            $each->params()->create(['name' => 'seo_hreflang_uk', 'value' => '/'.self::UK.'/'.self::UK_SLUG.'/']);
            $each->params()->create(['name' => 'seo_hreflang_ru', 'value' => '/news/'.self::RU_SLUG.'/']);
        }
    }

    private function page(string $uk, ?string $ru, bool $published = true): void
    {
        $page = StaticPage::create(['is_published' => $published, 'sort' => 0]);
        $page->translations()->create(['locale' => 'uk', 'slug' => $uk, 'name' => 'N', 'title' => '', 'content' => '<p>t</p>']);
        if ($ru !== null) {
            $page->translations()->create(['locale' => 'ru', 'slug' => $ru, 'name' => 'N', 'title' => '', 'content' => '<p>t</p>']);
        }
    }

    /** @return array<string, list<string>> path => the `hreflang href` lines of the record */
    private function records(string $xml): array
    {
        $document = new \DOMDocument;
        $this->assertTrue($document->loadXML($xml), 'the sitemap is well-formed XML');
        $root = 'http://'.config('sites.prokat.host');
        $records = [];
        foreach ($document->getElementsByTagName('url') as $url) {
            $path = substr($url->getElementsByTagName('loc')->item(0)->textContent, strlen($root));
            $records[$path] = [];
            foreach ($url->getElementsByTagName('link') as $link) {
                $records[$path][] = $link->getAttribute('hreflang').' '.substr($link->getAttribute('href'), strlen($root));
            }
        }

        return $records;
    }

    public function test_it_lists_exactly_the_addresses_that_answer_200_and_asking_each_proves_it(): void
    {
        $this->seed200();

        $response = $this->get($this->at('/sitemap.xml'))->assertOk();
        $this->assertStringStartsWith('application/xml', $response->headers->get('Content-Type'));
        $records = $this->records($response->getContent());

        $expected = [
            '/', '/ru/',
            '/category/tents/', '/ru/category/tents/',
            '/product/p-one/', '/ru/product/p-one/',
            '/kontakti/', '/ru/contact/',
            '/privacy-policy/',
            '/news/', '/'.self::UK.'/',
            '/'.self::UK.'/'.self::UK_SLUG.'/', '/news/'.self::RU_SLUG.'/', '/'.self::UK.'/alone/',
        ];
        $listed = array_keys($records);
        foreach ((array) config('sites.landings.pages') as $page) {
            $expected[] = '/'.$page['slug']['uk'].'/';
            $expected[] = '/ru/'.$page['slug']['ru'].'/';
        }
        $this->assertCount(3, (array) config('sites.landings.pages'));
        foreach ($expected as $path) {
            $this->assertContains($path, $listed, $path);
        }
        foreach (['/category/off/', '/category/inside-off/', '/category/prokat-ledorubov-Kiev/', '/product/p-hidden/', '/sposobi-oplati/', '/ru/sposoby-oplaty/', '/'.self::UK.'/a-draft/', '/ru/privacy-policy/'] as $path) {
            $this->assertNotContains($path, $listed, "{$path} must not be listed");
        }

        $codes = [];
        foreach ($listed as $path) {
            $code = $this->get($this->at($path))->getStatusCode();
            $codes[$code] = ($codes[$code] ?? 0) + 1;
        }
        $this->assertSame([200 => count($listed)], $codes, 'every listed address answers 200');
        $this->assertSame(array_values(array_unique($listed)), $listed, 'no address twice');
    }

    public function test_the_alternates_are_the_set_the_page_prints_and_there_is_no_priority_changefreq_or_lastmod(): void
    {
        $this->seed200();
        $xml = $this->get($this->at('/sitemap.xml'))->getContent();
        $records = $this->records($xml);

        $this->assertSame(['uk /category/tents/', 'ru /ru/category/tents/', 'x-default /category/tents/'], $records['/category/tents/']);
        $this->assertSame(['uk /category/tents/', 'ru /ru/category/tents/', 'x-default /category/tents/'], $records['/ru/category/tents/']);
        $this->assertSame(['uk /', 'ru /ru/', 'x-default /'], $records['/']);
        $this->assertSame(['uk /kontakti/', 'ru /ru/contact/', 'x-default /kontakti/'], $records['/ru/contact/']);
        $this->assertSame([], $records['/privacy-policy/'], 'the privacy policy prints no hreflang and so has none here');
        $this->assertSame([], $records['/'.self::UK.'/alone/'], 'a post with no pair has none');
        $this->assertSame(
            ['uk /'.self::UK.'/'.self::UK_SLUG.'/', 'ru /news/'.self::RU_SLUG.'/', 'x-default /'.self::UK.'/'.self::UK_SLUG.'/'],
            $records['/news/'.self::RU_SLUG.'/'],
        );

        // The page itself prints the same set.
        $page = $this->get($this->at('/ru/category/tents/'))->getContent();
        foreach ($records['/ru/category/tents/'] as $line) {
            [$lang, $path] = explode(' ', $line);
            $this->assertStringContainsString('<link rel="alternate" hreflang="'.$lang.'" href="http://'.config('sites.prokat.host').$path.'">', $page);
        }

        foreach (['priority', 'changefreq', 'lastmod'] as $tag) {
            $this->assertStringNotContainsString("<{$tag}", $xml, $tag);
        }
        $this->assertStringContainsString('<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:xhtml="http://www.w3.org/1999/xhtml">', $xml);
    }

    public function test_robots_has_production_s_six_prohibitions_and_names_the_sitemap_by_the_host_of_the_request(): void
    {
        $body = $this->get($this->at('/robots.txt'))->assertOk()->getContent();
        $this->assertStringStartsWith('text/plain', $this->get($this->at('/robots.txt'))->headers->get('Content-Type'));

        $lines = array_values(array_filter(array_map('trim', explode("\n", $body)), fn ($l) => $l !== ''));
        $this->assertSame([
            'User-agent: *',
            'Disallow: /my/', 'Disallow: /checkout/', 'Disallow: /cart/',
            'Disallow: /ru/my/', 'Disallow: /ru/checkout/', 'Disallow: /ru/cart/',
            'Sitemap: http://'.config('sites.prokat.host').'/sitemap.xml',
        ], $lines);

        $production = base_path('../legacy/prokat/robots.txt');
        if (is_file($production)) {
            $theirs = array_values(array_filter(array_map('trim', explode("\n", (string) file_get_contents($production))), fn ($l) => $l !== ''));
            $this->assertSame(array_slice($theirs, 0, 7), array_slice($lines, 0, 7), 'the prohibitions are production\'s, line for line');
            $this->assertSame('Sitemap: https://prokat.mandrivnyk.kiev.ua/sitemap.xml', $theirs[7]);
        }
    }

    public function test_the_verifying_command_follows_the_snapshot_and_turns_red_on_a_new_or_a_vanished_record(): void
    {
        $this->seed200();
        $snapshot = $this->snapshotOfTheSitemap();

        $this->artisan('sites:sitemap:verify', ['--snapshot' => $snapshot])->assertExitCode(0);

        $this->product('p-new');
        $this->artisan('sites:sitemap:verify', ['--snapshot' => $snapshot])
            ->expectsOutputToContain('EXTRA /product/p-new/')->assertExitCode(1);

        \App\Modules\Rental\Models\CatalogueProduct::where('slug', 'p-new')->delete();
        \App\Modules\Rental\Models\CatalogueProduct::where('slug', 'p-one')->update(['is_published' => false]);
        $this->artisan('sites:sitemap:verify', ['--snapshot' => $snapshot])
            ->expectsOutputToContain('MISSING /product/p-one/')->assertExitCode(1);

        unlink($snapshot);
    }

    public function test_the_verifying_command_names_a_listed_address_that_does_not_answer_200(): void
    {
        $this->seed200();
        // A slug with a slash is listed as `/product/a/b/` (StorefrontUrl splits on it), which the router does not take for the product.
        $this->product('a/b');
        $snapshot = $this->snapshotOfTheSitemap();

        $this->artisan('sites:sitemap:verify', ['--snapshot' => $snapshot])
            ->expectsOutputToContain('NOT 200 (404) /product/a/b/')->assertExitCode(1);

        unlink($snapshot);
    }

    /** A snapshot of what the sitemap says now, plus a 301 and a 404 that must not be in the sitemap. */
    private function snapshotOfTheSitemap(): string
    {
        $theirs = 'https://prokat.mandrivnyk.kiev.ua';
        $pages = [];
        foreach ($this->records($this->get($this->at('/sitemap.xml'))->getContent()) as $path => $lines) {
            $hreflang = [];
            foreach ($lines as $line) {
                [$lang, $to] = explode(' ', $line);
                $hreflang[$lang] = $theirs.$to;
            }
            $pages[] = $this->row($theirs.$path, 200, $hreflang);
        }
        $pages[] = $this->row($theirs.'/ua/', 301, []);
        $pages[] = $this->row($theirs.'/probe/', 404, []);

        $file = sys_get_temp_dir().'/p336-'.bin2hex(random_bytes(4)).'.json';
        file_put_contents($file, json_encode(['captured_at' => '2026-09-22', 'robots_txt_hash' => null, 'source_url' => $theirs.'/', 'pages' => $pages]));

        return $file;
    }

    /** @param array<string, string> $hreflang */
    private function row(string $url, int $status, array $hreflang): array
    {
        return [
            'url' => $url, 'status' => $status, 'redirect_to' => $status === 301 ? $url : null, 'canonical' => $status === 200 ? $url : null,
            'hreflang' => $hreflang, 'title' => 't', 'meta_description' => 'd', 'h1' => 'h', 'json_ld_types' => [], 'noindex' => false, 'text_length' => 1,
        ];
    }
}
