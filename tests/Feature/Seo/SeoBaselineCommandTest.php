<?php

namespace Tests\Feature\Seo;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\TestCase;

/**
 * `seo:baseline` is new tooling (docs/tasks/P-03-seo-baseline.md), not a legacy
 * port. Every HTTP call is faked: no test here is allowed to reach the network,
 * which is also true with outbound access disabled.
 */
class SeoBaselineCommandTest extends TestCase
{
    private const HOST = 'prokat.mandrivnyk.kiev.ua';

    private const BASE = 'https://prokat.mandrivnyk.kiev.ua';

    private ?string $writtenFile = null;

    protected function tearDown(): void
    {
        if ($this->writtenFile !== null && is_file($this->writtenFile)) {
            unlink($this->writtenFile);
        }
        parent::tearDown();
    }

    private function fakeStorefront(): void
    {
        Http::fake([
            self::BASE.'/sitemap.xml' => Http::response(
                '<?xml version="1.0" encoding="UTF-8"?>'
                .'<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'
                .'<url><loc>'.self::BASE.'/</loc></url>'
                .'<url><loc>'.self::BASE.'/category/prokat-arenda-palatok-kiev/</loc></url>'
                .'</urlset>',
                200,
                ['Content-Type' => 'application/xml']
            ),
            self::BASE.'/' => Http::response(
                '<html lang="uk-UA"><head><title>Mandrivnyk</title>'
                .'<link rel="canonical" href="'.self::BASE.'/">'
                .'</head><body><h1>Прокат спорядження</h1></body></html>',
                200
            ),
            self::BASE.'/category/prokat-arenda-palatok-kiev/' => Http::response(
                '<html lang="uk-UA"><head><title>Намети</title>'
                .'<link rel="canonical" href="'.self::BASE.'/category/prokat-arenda-palatok-kiev/">'
                .'<script type="application/ld+json">{"@type":"ItemList"}</script>'
                .'</head><body><h1>Прокат наметів</h1></body></html>',
                200
            ),
            self::BASE.'/ua/' => Http::response('', 301, ['Location' => self::BASE.'/']),
            self::BASE.'/ua/faq/' => Http::response('', 301, ['Location' => self::BASE.'/faq/']),
            self::BASE.'/seo-baseline-check-nonexistent-page/' => Http::response(
                '<html><head><title>Сторінку не знайдено | Mandrivnyk</title>'
                .'<meta name="robots" content="noindex,follow"></head><body></body></html>',
                404
            ),
            self::BASE.'/robots.txt' => Http::response("User-agent: *\nDisallow: /my/\n", 200),
        ]);
    }

    public function test_fails_without_the_required_url_option(): void
    {
        Http::fake();

        $this->artisan('seo:baseline')->assertExitCode(1);

        Http::assertNothingSent();
    }

    public function test_fails_for_an_invalid_url(): void
    {
        Http::fake();

        $this->artisan('seo:baseline', ['--url' => 'not-a-url'])->assertExitCode(1);

        Http::assertNothingSent();
    }

    public function test_writes_a_deterministic_snapshot_covering_sitemap_and_control_addresses(): void
    {
        $this->fakeStorefront();
        Sleep::fake();

        $this->artisan('seo:baseline', ['--url' => self::BASE, '--delay' => 0])
            ->assertExitCode(0);

        $path = base_path('docs/seo/'.self::HOST.'-'.now()->toDateString().'.json');
        $this->writtenFile = $path;
        $this->assertFileExists($path);

        $data = json_decode(file_get_contents($path), true);

        $this->assertSame(self::BASE, $data['source_url']);
        $this->assertSame(hash('sha256', "User-agent: *\nDisallow: /my/\n"), $data['robots_txt_hash']);

        $urls = array_column($data['pages'], 'url');
        sort($urls);
        $this->assertSame($urls, array_values($urls), 'pages must be sorted by url');

        $byUrl = array_column($data['pages'], null, 'url');

        $this->assertSame(200, $byUrl[self::BASE.'/']['status']);
        $this->assertSame('Mandrivnyk', $byUrl[self::BASE.'/']['title']);

        $category = $byUrl[self::BASE.'/category/prokat-arenda-palatok-kiev/'];
        $this->assertSame(['ItemList'], $category['json_ld_types']);
        $this->assertSame('Прокат наметів', $category['h1']);

        $this->assertSame(301, $byUrl[self::BASE.'/ua/']['status']);
        $this->assertSame(self::BASE.'/', $byUrl[self::BASE.'/ua/']['redirect_to']);
        $this->assertSame(301, $byUrl[self::BASE.'/ua/faq/']['status']);
        $this->assertSame(self::BASE.'/faq/', $byUrl[self::BASE.'/ua/faq/']['redirect_to']);

        $missing = $byUrl[self::BASE.'/seo-baseline-check-nonexistent-page/'];
        $this->assertSame(404, $missing['status']);
        $this->assertTrue($missing['noindex']);
        $this->assertSame('Сторінку не знайдено | Mandrivnyk', $missing['title']);

        // Keys of a page object are sorted alphabetically, for a readable git diff.
        $this->assertSame(
            ['canonical', 'h1', 'hreflang', 'json_ld_types', 'meta_description', 'noindex', 'redirect_to', 'status', 'text_length', 'title', 'url'],
            array_keys($byUrl[self::BASE.'/'])
        );
    }

    public function test_limit_restricts_sitemap_urls_but_control_addresses_are_always_included(): void
    {
        $this->fakeStorefront();
        Sleep::fake();

        $this->artisan('seo:baseline', ['--url' => self::BASE, '--delay' => 0, '--limit' => 1])
            ->assertExitCode(0);

        $path = base_path('docs/seo/'.self::HOST.'-'.now()->toDateString().'.json');
        $this->writtenFile = $path;
        $data = json_decode(file_get_contents($path), true);

        $urls = array_column($data['pages'], 'url');

        // 1 sitemap URL (limited) + /ua/ + /ua/faq/ + the nonexistent-page check = 4.
        $this->assertCount(4, $urls);
        $this->assertContains(self::BASE.'/ua/', $urls);
        $this->assertContains(self::BASE.'/ua/faq/', $urls);
        $this->assertContains(self::BASE.'/seo-baseline-check-nonexistent-page/', $urls);
    }

    public function test_sleeps_between_requests_when_a_delay_is_set(): void
    {
        $this->fakeStorefront();
        Sleep::fake();

        $this->artisan('seo:baseline', ['--url' => self::BASE, '--delay' => 300, '--limit' => 1])
            ->assertExitCode(0);

        $path = base_path('docs/seo/'.self::HOST.'-'.now()->toDateString().'.json');
        $this->writtenFile = $path;

        // 1 sitemap URL + 2 control addresses + the nonexistent check = 4 pages, so 3 pauses.
        Sleep::assertSleptTimes(3);
    }
}
