<?php

namespace Tests\Feature\Sites;

use App\Modules\Seo\Baseline\Snapshot;
use App\Modules\Sites\Parity\KnownSnapshotDivergences;
use App\Modules\Sites\Parity\ParityResult;
use App\Modules\Sites\Parity\SnapshotParity;
use Tests\TestCase;

/**
 * P-322: a divergence the named list explains is counted apart and does not fail; a new one is unexplained and
 * fails; a listed row that stopped being true fails too. No database: the transport is a closure.
 */
class SnapshotParityKnownTest extends TestCase
{
    private const ROOT = 'https://prokat.mandrivnyk.kiev.ua';

    private const PATH = '/product/tent-one/';

    private function snapshot(): Snapshot
    {
        return Snapshot::fromJson((string) json_encode([
            'captured_at' => '2026-09-22', 'robots_txt_hash' => null, 'source_url' => self::ROOT.'/',
            'pages' => [[
                'url' => self::ROOT.self::PATH, 'status' => 200, 'redirect_to' => null, 'canonical' => self::ROOT.self::PATH,
                'hreflang' => [], 'title' => 'The title', 'meta_description' => 'The description', 'h1' => 'x',
                'json_ld_types' => [], 'noindex' => false, 'text_length' => 1,
            ]],
        ]));
    }

    /** @param array<string, array{0: list<string>, 1: string}> $known */
    private function compare(string $title, string $description, array $known): ParityResult
    {
        $body = '<html><head><title>'.$title.'</title><meta name="description" content="'.$description.'">'
            .'<link rel="canonical" href="http://ours'.self::PATH.'"></head><body></body></html>';

        return (new SnapshotParity(fn () => ['status' => 200, 'location' => null, 'body' => $body]))
            ->run($this->snapshot(), 'http://ours', withText: true, known: $known);
    }

    private function listed(array $fields = ['title']): array
    {
        return [self::PATH => [$fields, 'a reason']];
    }

    public function test_a_listed_divergence_is_known_not_unexplained_and_the_run_is_clean(): void
    {
        $result = $this->compare('Our title', 'The description', $this->listed());

        $this->assertSame([], $result->mismatches);
        $this->assertSame([], $result->stale);
        $this->assertCount(1, $result->known);
        $this->assertSame('a reason', $result->known[0]['reason']);
        $this->assertTrue($result->clean());
        $this->assertSame(1, $result->textCompared, 'the page is still compared: a listed row hides the divergence, not the field');
    }

    public function test_an_unlisted_divergence_is_unexplained_and_the_run_is_not_clean(): void
    {
        $result = $this->compare('The title', 'Our description', $this->listed());

        $this->assertCount(1, $result->mismatches, 'the description differs, and only the title is listed');
        $this->assertSame(['meta_description'], array_keys($result->mismatches[0]['fields']));
        $this->assertFalse($result->clean());

        $nothing = $this->compare('Our title', 'The description', []);
        $this->assertCount(1, $nothing->mismatches);
        $this->assertSame([], $nothing->known);
        $this->assertFalse($nothing->clean());
    }

    public function test_a_second_field_on_a_listed_page_is_unexplained_not_swallowed(): void
    {
        $result = $this->compare('Our title', 'Our description', $this->listed());

        $this->assertSame(['title', 'meta_description'], array_keys($result->mismatches[0]['fields']));
        $this->assertSame([], $result->known);
        $this->assertSame([self::PATH => ['title']], $result->stale, 'the row did not hold as listed');
        $this->assertFalse($result->clean());
    }

    public function test_a_listed_row_whose_text_came_to_agree_turns_the_run_red(): void
    {
        $result = $this->compare('The title', 'The description', $this->listed());

        $this->assertSame([], $result->mismatches);
        $this->assertSame([self::PATH => ['title']], $result->stale);
        $this->assertFalse($result->clean());
    }

    public function test_the_list_of_today_has_one_row_and_every_reason_is_counted(): void
    {
        // P-328: the nine rows of blog posts' hreflang left when the pairs were read from the data.
        $this->assertCount(1, KnownSnapshotDivergences::all());
        $this->assertSame([
            KnownSnapshotDivergences::REWRITTEN => 1,
        ], KnownSnapshotDivergences::byReason());
        foreach (KnownSnapshotDivergences::all() as $path => [$fields]) {
            $this->assertStringStartsWith('/', $path);
            $this->assertNotSame([], $fields, $path);
            $this->assertEqualsCanonicalizing(
                str_contains($path, '/news/') || str_starts_with($path, '/turistichniy-prokat-mandrivnyk/') ? ['hreflang'] : ['title', 'meta_description'],
                $fields,
                $path,
            );
        }
    }
}
