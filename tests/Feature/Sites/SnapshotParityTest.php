<?php

namespace Tests\Feature\Sites;

use App\Modules\Seo\Baseline\Snapshot;
use App\Modules\Sites\Parity\ParityResult;
use App\Modules\Sites\Parity\SnapshotParity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-304: the frame against the production snapshot of P-03 (454 records). Every product and
 * category slug the snapshot names is created in the test database, so what is under test is the
 * frame - routing, case, slash, language, canonical, hreflang - not the contents of any one database.
 * The same comparison runs against a real database with `artisan sites:snapshot:parity`.
 */
class SnapshotParityTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    private const SNAPSHOT = 'docs/seo/prokat.mandrivnyk.kiev.ua-2026-09-22.json';

    private Snapshot $snapshot;

    protected function setUp(): void
    {
        parent::setUp();

        $this->snapshot = Snapshot::fromJson((string) file_get_contents(base_path(self::SNAPSHOT)));
    }

    /**
     * @return array{products: list<string>, categories: list<string>}
     */
    private function slugsOfTheSnapshot(): array
    {
        $found = ['product' => [], 'category' => []];
        foreach ($this->snapshot->pages as $page) {
            if ($page->status === 200 && preg_match('~^https://[^/]+/(?:ru/)?(product|category)/([^/]+)/$~', $page->url, $m)) {
                $found[$m[1]][rawurldecode($m[2])] = true;
            }
        }

        return ['products' => array_keys($found['product']), 'categories' => array_keys($found['category'])];
    }

    private function parity(): ParityResult
    {
        $root = 'http://'.config('sites.prokat.host');
        $fetch = function (string $path): array {
            $response = $this->get($this->at($path));

            return ['status' => $response->getStatusCode(), 'location' => $response->headers->get('Location'), 'body' => (string) $response->getContent()];
        };

        return (new SnapshotParity($fetch))->run($this->snapshot, $root);
    }

    public function test_the_snapshot_has_the_numbers_the_card_relies_on(): void
    {
        $slugs = $this->slugsOfTheSnapshot();

        $this->assertCount(454, $this->snapshot->pages);
        $this->assertCount(151, $slugs['products']);
        $this->assertCount(55, $slugs['categories']);
        $this->assertSame(27, count(array_filter($slugs['products'], static fn (string $s) => $s !== strtolower($s))));
        $this->assertSame(23, count(array_filter($slugs['categories'], static fn (string $s) => $s !== strtolower($s))));
    }

    public function test_every_address_the_frame_answers_matches_the_snapshot_and_none_is_lost(): void
    {
        $slugs = $this->slugsOfTheSnapshot();
        foreach ($slugs['products'] as $slug) {
            $this->product($slug);
        }
        foreach ($slugs['categories'] as $slug) {
            $this->category($slug);
        }

        $result = $this->parity();

        $this->assertSame([], $result->mismatches, 'the frame disagrees with the snapshot');
        $this->assertSame(454, $result->total);
        // 2 home + 110 category + 302 product + 2 `/ua/` redirects + the 404 probe + the six intent
        // landings (P-321: 417 before them).
        $this->assertSame(423, $result->checked);
        // What is left is static pages (11 uk + 10 ru) and the blog (8 + 8): their own cards.
        $kinds = $result->unansweredByKind();
        foreach (['home', 'category', 'product', 'ua'] as $kind) {
            $this->assertArrayNotHasKey($kind, $kinds, "{$kind} addresses must all be answered");
        }
        $this->assertSame(8, $kinds['news'], 'the Russian blog stays under the root, /news/');
        $this->assertCount(31, $result->unanswered, '37 before the six landings of P-321');
    }

    public function test_a_missing_record_is_reported_as_not_answered_and_never_as_a_pass(): void
    {
        $slugs = $this->slugsOfTheSnapshot();
        foreach (array_slice($slugs['products'], 1) as $slug) {
            $this->product($slug);
        }
        foreach ($slugs['categories'] as $slug) {
            $this->category($slug);
        }

        $result = $this->parity();

        $this->assertSame([], $result->mismatches);
        $this->assertSame(2, $result->unansweredByKind()['product'] - 0, 'one product missing = two addresses (uk, ru) not answered');
    }
}
