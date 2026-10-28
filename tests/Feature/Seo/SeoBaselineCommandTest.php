<?php

namespace Tests\Feature\Seo;

use Carbon\CarbonImmutable;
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

    /** P-262: the run writes here, outside the repository, never into docs/seo. */
    private string $outDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->outDir = sys_get_temp_dir().'/seo-baseline-test-'.bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->outDir.'/*') ?: [] as $file) {
            unlink($file);
        }
        if (is_dir($this->outDir)) {
            rmdir($this->outDir);
        }
        parent::tearDown();
    }

    /**
     * The calendar date of the shop, written without ShopTime on purpose: a test that asks the code what day it is
     * passes when the code takes the date from Mars. The zone is the one config/shop.php names, spelt out here.
     */
    private function kyivToday(): string
    {
        return now('Europe/Kyiv')->toDateString();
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
                .'<meta property="og:title" content="Намети для походу">'
                .'</head><body><h1>Прокат наметів</h1><h2>Порівняння</h2><h3>Двомісні</h3></body></html>',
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

        $this->artisan('seo:baseline', ['--url' => self::BASE, '--delay' => 0, '--directory' => $this->outDir])
            ->assertExitCode(0);

        $path = $this->outDir.'/'.self::HOST.'-'.$this->kyivToday().'.json';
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
        // P-445: the crawl records the card and the outline; a page that prints none records an empty object, not a missing key.
        $this->assertSame(['og:title' => ['Намети для походу']], $category['og']);
        $this->assertSame(['h2' => ['Порівняння'], 'h3' => ['Двомісні']], $category['headings']);
        $this->assertSame([], $byUrl[self::BASE.'/']['og']);
        $this->assertSame(['h2' => [], 'h3' => []], $byUrl[self::BASE.'/']['headings']);

        $this->assertSame(301, $byUrl[self::BASE.'/ua/']['status']);
        $this->assertSame(self::BASE.'/', $byUrl[self::BASE.'/ua/']['redirect_to']);
        $this->assertSame(301, $byUrl[self::BASE.'/ua/faq/']['status']);
        $this->assertSame(self::BASE.'/faq/', $byUrl[self::BASE.'/ua/faq/']['redirect_to']);

        $missing = $byUrl[self::BASE.'/seo-baseline-check-nonexistent-page/'];
        $this->assertSame(404, $missing['status']);
        $this->assertTrue($missing['noindex']);
        $this->assertSame('Сторінку не знайдено | Mandrivnyk', $missing['title']);

        // Keys of a page object are sorted alphabetically, for a readable git diff. P-445 added `headings` and `og`
        // to what a crawl records; every other key is the one it always was.
        $this->assertSame(
            ['canonical', 'h1', 'headings', 'hreflang', 'json_ld_types', 'meta_description', 'noindex', 'og', 'redirect_to', 'status', 'text_length', 'title', 'url'],
            array_keys($byUrl[self::BASE.'/'])
        );
    }

    public function test_limit_restricts_sitemap_urls_but_control_addresses_are_always_included(): void
    {
        $this->fakeStorefront();
        Sleep::fake();

        $this->artisan('seo:baseline', ['--url' => self::BASE, '--delay' => 0, '--limit' => 1, '--directory' => $this->outDir])
            ->assertExitCode(0);

        $path = $this->outDir.'/'.self::HOST.'-'.$this->kyivToday().'.json';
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

        $this->artisan('seo:baseline', ['--url' => self::BASE, '--delay' => 300, '--limit' => 1, '--directory' => $this->outDir])
            ->assertExitCode(0);

        $path = $this->outDir.'/'.self::HOST.'-'.$this->kyivToday().'.json';

        // 1 sitemap URL + 2 control addresses + the nonexistent check = 4 pages, so 3 pauses.
        Sleep::assertSleptTimes(3);
    }

    /**
     * P-262: the file name carries the shop's date, which is not the UTC date for three hours of every day.
     * The clock is frozen on both sides of Kyiv midnight (EEST, UTC+3 on 2026-10-12): 23:30 and 00:30 local.
     * Expected names are literals, so the test fails at any hour of the real day if the code reads the UTC date.
     */
    public function test_the_file_is_named_by_the_shop_date_on_both_sides_of_kyiv_midnight(): void
    {
        $this->fakeStorefront();
        Sleep::fake();

        foreach ([
            '2026-10-12 20:30:00 UTC' => '2026-10-12',
            '2026-10-12 21:30:00 UTC' => '2026-10-13',
        ] as $utc => $expected) {
            $this->travelTo(CarbonImmutable::parse($utc));

            $this->artisan('seo:baseline', ['--url' => self::BASE, '--delay' => 0, '--limit' => 1, '--directory' => $this->outDir])
                ->assertExitCode(0);

            $this->assertFileExists($this->outDir.'/'.self::HOST.'-'.$expected.'.json', "at {$utc}");
        }
        $this->assertCount(2, glob($this->outDir.'/*'));
    }

    public function test_a_run_with_a_directory_leaves_docs_seo_alone(): void
    {
        $this->fakeStorefront();
        Sleep::fake();
        $before = glob(base_path('docs/seo/*'));

        $this->artisan('seo:baseline', ['--url' => self::BASE, '--delay' => 0, '--limit' => 1, '--directory' => $this->outDir])
            ->assertExitCode(0);

        $this->assertSame($before, glob(base_path('docs/seo/*')));
        $this->assertCount(1, glob($this->outDir.'/*'));
    }
}
