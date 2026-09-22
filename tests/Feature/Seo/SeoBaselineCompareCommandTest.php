<?php

namespace Tests\Feature\Seo;

use App\Modules\Seo\Baseline\PageSnapshot;
use App\Modules\Seo\Baseline\Snapshot;
use Tests\TestCase;

class SeoBaselineCompareCommandTest extends TestCase
{
    /** @var list<string> */
    private array $tempFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        parent::tearDown();
    }

    private function writeSnapshot(Snapshot $snapshot): string
    {
        $path = tempnam(sys_get_temp_dir(), 'seo-baseline-').'.json';
        file_put_contents($path, $snapshot->toJson());
        $this->tempFiles[] = $path;

        return $path;
    }

    private function page(string $url, array $overrides = []): PageSnapshot
    {
        $defaults = [
            'url' => $url,
            'status' => 200,
            'redirectTo' => null,
            'canonical' => 'https://prokat.mandrivnyk.kiev.ua'.$url,
            'hreflang' => [
                'uk' => 'https://prokat.mandrivnyk.kiev.ua'.$url,
                'ru' => 'https://prokat.mandrivnyk.kiev.ua/ru'.$url,
            ],
            'title' => 'Title',
            'metaDescription' => 'Description',
            'h1' => 'H1',
            'jsonLdTypes' => ['Product'],
            'noindex' => false,
            'textLength' => 1000,
        ];

        return new PageSnapshot(...array_merge($defaults, $overrides));
    }

    public function test_reports_no_differences_and_exits_zero_for_identical_snapshots(): void
    {
        $page = $this->page('/product/x/');
        $before = $this->writeSnapshot(new Snapshot('https://prokat.mandrivnyk.kiev.ua', 'a', 'hash', [$page]));
        $after = $this->writeSnapshot(new Snapshot('https://prokat.mandrivnyk.kiev.ua', 'b', 'hash', [$page]));

        $this->artisan('seo:baseline:compare', ['before' => $before, 'after' => $after])
            ->expectsOutputToContain('No differences found.')
            ->assertExitCode(0);
    }

    public function test_exits_non_zero_and_reports_a_blocking_change(): void
    {
        $before = $this->writeSnapshot(new Snapshot(
            'https://prokat.mandrivnyk.kiev.ua',
            'a',
            'hash',
            [$this->page('/product/x/', ['status' => 200])]
        ));
        $after = $this->writeSnapshot(new Snapshot(
            'https://prokat.mandrivnyk.kiev.ua',
            'b',
            'hash',
            [$this->page('/product/x/', ['status' => 404])]
        ));

        $this->artisan('seo:baseline:compare', ['before' => $before, 'after' => $after])
            ->expectsOutputToContain('Status code changed [blocking] (1):')
            ->assertExitCode(1);
    }

    public function test_reports_and_blocks_on_a_text_drop_over_20_percent(): void
    {
        $before = $this->writeSnapshot(new Snapshot(
            'https://prokat.mandrivnyk.kiev.ua',
            'a',
            'hash',
            [$this->page('/product/x/', ['textLength' => 1000])]
        ));
        $after = $this->writeSnapshot(new Snapshot(
            'https://prokat.mandrivnyk.kiev.ua',
            'b',
            'hash',
            [$this->page('/product/x/', ['textLength' => 500])]
        ));

        $this->artisan('seo:baseline:compare', ['before' => $before, 'after' => $after])
            ->expectsOutputToContain('Text volume dropped more than 20% [blocking]')
            ->assertExitCode(1);
    }

    public function test_reports_a_removed_url_and_blocks(): void
    {
        $before = $this->writeSnapshot(new Snapshot(
            'https://prokat.mandrivnyk.kiev.ua',
            'a',
            'hash',
            [$this->page('/product/kept/'), $this->page('/product/removed/')]
        ));
        $after = $this->writeSnapshot(new Snapshot(
            'https://prokat.mandrivnyk.kiev.ua',
            'b',
            'hash',
            [$this->page('/product/kept/')]
        ));

        $this->artisan('seo:baseline:compare', ['before' => $before, 'after' => $after])
            ->expectsOutputToContain('URL removed [blocking] (1):')
            ->assertExitCode(1);
    }

    public function test_reports_an_added_url_or_json_ld_type_but_does_not_block(): void
    {
        $before = $this->writeSnapshot(new Snapshot(
            'https://prokat.mandrivnyk.kiev.ua',
            'a',
            'hash',
            [$this->page('/product/kept/', ['jsonLdTypes' => ['Product']])]
        ));
        $after = $this->writeSnapshot(new Snapshot(
            'https://prokat.mandrivnyk.kiev.ua',
            'b',
            'hash',
            [
                $this->page('/product/kept/', ['jsonLdTypes' => ['Product', 'AggregateOffer']]),
                $this->page('/product/added/'),
            ]
        ));

        $this->artisan('seo:baseline:compare', ['before' => $before, 'after' => $after])
            ->expectsOutputToContain('URL added [informational]')
            ->expectsOutputToContain('JSON-LD type added [informational]')
            ->assertExitCode(0);
    }

    public function test_fails_when_a_snapshot_file_is_missing(): void
    {
        $existing = $this->writeSnapshot(new Snapshot('https://prokat.mandrivnyk.kiev.ua', 'a', 'hash', []));

        $this->artisan('seo:baseline:compare', ['before' => $existing, 'after' => '/no/such/file.json'])
            ->assertExitCode(1);
    }

    public function test_fails_for_an_unparseable_snapshot_file(): void
    {
        $badPath = tempnam(sys_get_temp_dir(), 'seo-baseline-').'.json';
        file_put_contents($badPath, 'not json');
        $this->tempFiles[] = $badPath;
        $good = $this->writeSnapshot(new Snapshot('https://prokat.mandrivnyk.kiev.ua', 'a', 'hash', []));

        $this->artisan('seo:baseline:compare', ['before' => $badPath, 'after' => $good])
            ->assertExitCode(1);
    }
}
