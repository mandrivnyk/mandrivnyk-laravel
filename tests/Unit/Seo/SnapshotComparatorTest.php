<?php

namespace Tests\Unit\Seo;

use App\Modules\Seo\Baseline\PageSnapshot;
use App\Modules\Seo\Baseline\Snapshot;
use App\Modules\Seo\Baseline\SnapshotComparator;
use PHPUnit\Framework\TestCase;

/**
 * Covers every diff category from docs/tasks/P-03-seo-baseline.md plus the
 * "no differences" case, and checks which categories drive the exit code.
 */
class SnapshotComparatorTest extends TestCase
{
    private SnapshotComparator $comparator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->comparator = new SnapshotComparator;
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function page(array $overrides = []): PageSnapshot
    {
        $defaults = [
            'url' => 'https://prokat.mandrivnyk.kiev.ua/category/x/',
            'status' => 200,
            'redirectTo' => null,
            'canonical' => 'https://prokat.mandrivnyk.kiev.ua/category/x/',
            'hreflang' => [
                'uk' => 'https://prokat.mandrivnyk.kiev.ua/category/x/',
                'ru' => 'https://prokat.mandrivnyk.kiev.ua/ru/category/x/',
                'x-default' => 'https://prokat.mandrivnyk.kiev.ua/category/x/',
            ],
            'title' => 'Category X',
            'metaDescription' => 'Description',
            'h1' => 'Category X',
            'jsonLdTypes' => ['BreadcrumbList', 'Product'],
            'noindex' => false,
            'textLength' => 1000,
        ];
        $data = array_merge($defaults, $overrides);

        return new PageSnapshot(...$data);
    }

    private function snapshot(PageSnapshot ...$pages): Snapshot
    {
        return new Snapshot('https://prokat.mandrivnyk.kiev.ua', '2026-09-22T00:00:00+00:00', 'hash', $pages);
    }

    public function test_identical_snapshots_produce_no_differences_and_a_clean_exit(): void
    {
        $page = $this->page();
        $diff = $this->comparator->compare($this->snapshot($page), $this->snapshot($page));

        $this->assertTrue($diff->isEmpty());
        $this->assertFalse($diff->hasBlockingChanges());
        $this->assertSame("No differences found.\n", $diff->render());
    }

    public function test_flags_a_status_code_change_and_blocks(): void
    {
        $before = $this->page(['status' => 200]);
        $after = $this->page(['status' => 404]);

        $diff = $this->comparator->compare($this->snapshot($before), $this->snapshot($after));

        $this->assertCount(1, $diff->statusChanges);
        $this->assertSame(['url' => $before->url, 'before' => 200, 'after' => 404], $diff->statusChanges[0]);
        $this->assertTrue($diff->hasBlockingChanges());
    }

    public function test_flags_a_canonical_that_disappeared(): void
    {
        $before = $this->page(['canonical' => 'https://prokat.mandrivnyk.kiev.ua/category/x/']);
        $after = $this->page(['canonical' => null]);

        $diff = $this->comparator->compare($this->snapshot($before), $this->snapshot($after));

        $this->assertCount(1, $diff->canonicalChanges);
        $this->assertNull($diff->canonicalChanges[0]['after']);
        $this->assertTrue($diff->hasBlockingChanges());
    }

    public function test_flags_a_canonical_that_changed_value(): void
    {
        $before = $this->page(['canonical' => 'https://prokat.mandrivnyk.kiev.ua/category/x/']);
        $after = $this->page(['canonical' => 'https://prokat.mandrivnyk.kiev.ua/category/y/']);

        $diff = $this->comparator->compare($this->snapshot($before), $this->snapshot($after));

        $this->assertCount(1, $diff->canonicalChanges);
        $this->assertTrue($diff->hasBlockingChanges());
    }

    public function test_flags_a_hreflang_entry_that_disappeared_but_not_one_that_only_changed_value(): void
    {
        $before = $this->page(['hreflang' => [
            'uk' => 'https://prokat.mandrivnyk.kiev.ua/category/x/',
            'ru' => 'https://prokat.mandrivnyk.kiev.ua/ru/category/x/',
        ]]);
        $after = $this->page(['hreflang' => [
            'uk' => 'https://prokat.mandrivnyk.kiev.ua/category/x-renamed/',
        ]]);

        $diff = $this->comparator->compare($this->snapshot($before), $this->snapshot($after));

        $this->assertCount(1, $diff->hreflangLost);
        $this->assertSame('ru', $diff->hreflangLost[0]['locale']);
        $this->assertTrue($diff->hasBlockingChanges());
    }

    public function test_flags_noindex_appearing_but_not_noindex_disappearing(): void
    {
        $before = $this->page(['noindex' => false]);
        $after = $this->page(['noindex' => true]);

        $diff = $this->comparator->compare($this->snapshot($before), $this->snapshot($after));

        $this->assertCount(1, $diff->noindexAppeared);
        $this->assertTrue($diff->hasBlockingChanges());

        $reverseDiff = $this->comparator->compare($this->snapshot($after), $this->snapshot($before));
        $this->assertCount(0, $reverseDiff->noindexAppeared);
        $this->assertFalse($reverseDiff->hasBlockingChanges());
    }

    public function test_flags_a_title_change(): void
    {
        $before = $this->page(['title' => 'Old title']);
        $after = $this->page(['title' => 'New title']);

        $diff = $this->comparator->compare($this->snapshot($before), $this->snapshot($after));

        $this->assertCount(1, $diff->titleOrH1Changes);
        $this->assertSame('title', $diff->titleOrH1Changes[0]['field']);
        $this->assertTrue($diff->hasBlockingChanges());
    }

    public function test_flags_an_h1_change(): void
    {
        $before = $this->page(['h1' => 'Old H1']);
        $after = $this->page(['h1' => 'New H1']);

        $diff = $this->comparator->compare($this->snapshot($before), $this->snapshot($after));

        $this->assertCount(1, $diff->titleOrH1Changes);
        $this->assertSame('h1', $diff->titleOrH1Changes[0]['field']);
        $this->assertTrue($diff->hasBlockingChanges());
    }

    public function test_flags_a_json_ld_type_that_disappeared_but_not_a_new_one(): void
    {
        $before = $this->page(['jsonLdTypes' => ['BreadcrumbList', 'Product']]);
        $after = $this->page(['jsonLdTypes' => ['Product', 'AggregateOffer']]);

        $diff = $this->comparator->compare($this->snapshot($before), $this->snapshot($after));

        $this->assertCount(1, $diff->jsonLdTypesLost);
        $this->assertSame('BreadcrumbList', $diff->jsonLdTypesLost[0]['type']);
        $this->assertTrue($diff->hasBlockingChanges());
    }

    public function test_flags_a_text_volume_drop_over_20_percent_but_does_not_block(): void
    {
        $before = $this->page(['textLength' => 1000]);
        $after = $this->page(['textLength' => 700]);

        $diff = $this->comparator->compare($this->snapshot($before), $this->snapshot($after));

        $this->assertCount(1, $diff->textDropped);
        $this->assertFalse($diff->hasBlockingChanges());
        $this->assertFalse($diff->isEmpty());
    }

    public function test_does_not_flag_a_text_volume_drop_of_20_percent_or_less(): void
    {
        $before = $this->page(['textLength' => 1000]);
        $after = $this->page(['textLength' => 800]);

        $diff = $this->comparator->compare($this->snapshot($before), $this->snapshot($after));

        $this->assertCount(0, $diff->textDropped);
    }

    public function test_flags_urls_added_and_removed_but_does_not_block(): void
    {
        $kept = $this->page(['url' => 'https://prokat.mandrivnyk.kiev.ua/category/kept/']);
        $removed = $this->page(['url' => 'https://prokat.mandrivnyk.kiev.ua/category/removed/']);
        $added = $this->page(['url' => 'https://prokat.mandrivnyk.kiev.ua/category/added/']);

        $diff = $this->comparator->compare(
            $this->snapshot($kept, $removed),
            $this->snapshot($kept, $added)
        );

        $this->assertCount(2, $diff->urlsChanged);
        $changes = array_column($diff->urlsChanged, 'change', 'url');
        $this->assertSame('removed', $changes['https://prokat.mandrivnyk.kiev.ua/category/removed/']);
        $this->assertSame('added', $changes['https://prokat.mandrivnyk.kiev.ua/category/added/']);
        $this->assertFalse($diff->hasBlockingChanges());
        $this->assertFalse($diff->isEmpty());
    }
}
