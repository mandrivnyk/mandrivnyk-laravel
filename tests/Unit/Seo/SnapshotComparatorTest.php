<?php

namespace Tests\Unit\Seo;

use App\Modules\Seo\Baseline\PageSnapshot;
use App\Modules\Seo\Baseline\Snapshot;
use App\Modules\Seo\Baseline\SnapshotComparator;
use PHPUnit\Framework\TestCase;

/**
 * Covers every diff category from docs/tasks/P-03-seo-baseline.md plus the
 * "no differences" case, and checks the exit-code weight (blocking vs
 * informational) declared for each one.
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

    // -- Blocking: URL removed ------------------------------------------------

    public function test_flags_a_removed_url_and_blocks(): void
    {
        $kept = $this->page(['url' => 'https://prokat.mandrivnyk.kiev.ua/category/kept/']);
        $removed = $this->page(['url' => 'https://prokat.mandrivnyk.kiev.ua/category/removed/']);

        $diff = $this->comparator->compare($this->snapshot($kept, $removed), $this->snapshot($kept));

        $this->assertSame(
            ['url' => 'https://prokat.mandrivnyk.kiev.ua/category/removed/'],
            $diff->urlsRemoved[0]
        );
        $this->assertTrue($diff->hasBlockingChanges());
    }

    // -- Informational: URL added ---------------------------------------------

    public function test_flags_an_added_url_but_does_not_block(): void
    {
        $kept = $this->page(['url' => 'https://prokat.mandrivnyk.kiev.ua/category/kept/']);
        $added = $this->page(['url' => 'https://prokat.mandrivnyk.kiev.ua/category/added/']);

        $diff = $this->comparator->compare($this->snapshot($kept), $this->snapshot($kept, $added));

        $this->assertSame(
            ['url' => 'https://prokat.mandrivnyk.kiev.ua/category/added/'],
            $diff->urlsAdded[0]
        );
        $this->assertFalse($diff->hasBlockingChanges());
        $this->assertFalse($diff->isEmpty());
    }

    // -- Blocking: status code -------------------------------------------------

    public function test_flags_a_status_code_change_and_blocks(): void
    {
        $before = $this->page(['status' => 200]);
        $after = $this->page(['status' => 404]);

        $diff = $this->comparator->compare($this->snapshot($before), $this->snapshot($after));

        $this->assertCount(1, $diff->statusChanges);
        $this->assertSame(['url' => $before->url, 'before' => 200, 'after' => 404], $diff->statusChanges[0]);
        $this->assertTrue($diff->hasBlockingChanges());
    }

    // -- Blocking: canonical ----------------------------------------------------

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

    // -- Blocking: hreflang -------------------------------------------------

    public function test_flags_a_hreflang_entry_that_disappeared(): void
    {
        $before = $this->page(['hreflang' => [
            'uk' => 'https://prokat.mandrivnyk.kiev.ua/category/x/',
            'ru' => 'https://prokat.mandrivnyk.kiev.ua/ru/category/x/',
        ]]);
        $after = $this->page(['hreflang' => [
            'uk' => 'https://prokat.mandrivnyk.kiev.ua/category/x/',
        ]]);

        $diff = $this->comparator->compare($this->snapshot($before), $this->snapshot($after));

        $this->assertCount(1, $diff->hreflangChanges);
        $this->assertSame('ru', $diff->hreflangChanges[0]['locale']);
        $this->assertNull($diff->hreflangChanges[0]['after']);
        $this->assertTrue($diff->hasBlockingChanges());
    }

    public function test_flags_a_hreflang_href_that_changed_for_the_same_locale(): void
    {
        // Previously the gap this exact category filled: a surviving locale
        // whose target moved is not "gone", but it is still broken hreflang.
        $before = $this->page(['hreflang' => [
            'uk' => 'https://prokat.mandrivnyk.kiev.ua/category/x/',
            'ru' => 'https://prokat.mandrivnyk.kiev.ua/ru/category/x/',
        ]]);
        $after = $this->page(['hreflang' => [
            'uk' => 'https://prokat.mandrivnyk.kiev.ua/category/x/',
            'ru' => 'https://prokat.mandrivnyk.kiev.ua/ru/category/x-renamed/',
        ]]);

        $diff = $this->comparator->compare($this->snapshot($before), $this->snapshot($after));

        $this->assertCount(1, $diff->hreflangChanges);
        $this->assertSame('ru', $diff->hreflangChanges[0]['locale']);
        $this->assertSame('https://prokat.mandrivnyk.kiev.ua/ru/category/x-renamed/', $diff->hreflangChanges[0]['after']);
        $this->assertTrue($diff->hasBlockingChanges());
    }

    public function test_does_not_flag_a_brand_new_hreflang_locale(): void
    {
        $before = $this->page(['hreflang' => ['uk' => 'https://prokat.mandrivnyk.kiev.ua/category/x/']]);
        $after = $this->page(['hreflang' => [
            'uk' => 'https://prokat.mandrivnyk.kiev.ua/category/x/',
            'ru' => 'https://prokat.mandrivnyk.kiev.ua/ru/category/x/',
        ]]);

        $diff = $this->comparator->compare($this->snapshot($before), $this->snapshot($after));

        $this->assertCount(0, $diff->hreflangChanges);
        $this->assertFalse($diff->hasBlockingChanges());
    }

    // -- Blocking: noindex, both directions -----------------------------------

    public function test_flags_noindex_appearing_and_blocks(): void
    {
        $before = $this->page(['noindex' => false]);
        $after = $this->page(['noindex' => true]);

        $diff = $this->comparator->compare($this->snapshot($before), $this->snapshot($after));

        $this->assertCount(1, $diff->noindexChanges);
        $this->assertFalse($diff->noindexChanges[0]['before']);
        $this->assertTrue($diff->noindexChanges[0]['after']);
        $this->assertTrue($diff->hasBlockingChanges());
    }

    public function test_flags_noindex_disappearing_and_blocks(): void
    {
        // Previously the gap this exact category filled: losing noindex is a
        // regression too — see migration/03-seo.md on /brand/ and /tag/.
        $before = $this->page(['noindex' => true]);
        $after = $this->page(['noindex' => false]);

        $diff = $this->comparator->compare($this->snapshot($before), $this->snapshot($after));

        $this->assertCount(1, $diff->noindexChanges);
        $this->assertTrue($diff->noindexChanges[0]['before']);
        $this->assertFalse($diff->noindexChanges[0]['after']);
        $this->assertTrue($diff->hasBlockingChanges());
    }

    // -- Blocking: title / h1 --------------------------------------------------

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

    // -- Blocking: JSON-LD type lost -------------------------------------------

    public function test_flags_a_json_ld_type_that_disappeared_and_blocks(): void
    {
        $before = $this->page(['jsonLdTypes' => ['BreadcrumbList', 'Product']]);
        $after = $this->page(['jsonLdTypes' => ['Product']]);

        $diff = $this->comparator->compare($this->snapshot($before), $this->snapshot($after));

        $this->assertCount(1, $diff->jsonLdTypesLost);
        $this->assertSame('BreadcrumbList', $diff->jsonLdTypesLost[0]['type']);
        $this->assertTrue($diff->hasBlockingChanges());
    }

    // -- Informational: JSON-LD type added -------------------------------------

    public function test_flags_a_new_json_ld_type_but_does_not_block(): void
    {
        $before = $this->page(['jsonLdTypes' => ['Product']]);
        $after = $this->page(['jsonLdTypes' => ['Product', 'AggregateOffer']]);

        $diff = $this->comparator->compare($this->snapshot($before), $this->snapshot($after));

        $this->assertCount(1, $diff->jsonLdTypesAdded);
        $this->assertSame('AggregateOffer', $diff->jsonLdTypesAdded[0]['type']);
        $this->assertFalse($diff->hasBlockingChanges());
        $this->assertFalse($diff->isEmpty());
    }

    // -- Blocking: text volume drop --------------------------------------------

    public function test_flags_a_text_volume_drop_over_20_percent_and_blocks(): void
    {
        $before = $this->page(['textLength' => 1000]);
        $after = $this->page(['textLength' => 700]);

        $diff = $this->comparator->compare($this->snapshot($before), $this->snapshot($after));

        $this->assertCount(1, $diff->textDropped);
        $this->assertTrue($diff->hasBlockingChanges());
    }

    public function test_does_not_flag_a_text_volume_drop_of_20_percent_or_less(): void
    {
        $before = $this->page(['textLength' => 1000]);
        $after = $this->page(['textLength' => 800]);

        $diff = $this->comparator->compare($this->snapshot($before), $this->snapshot($after));

        $this->assertCount(0, $diff->textDropped);
        $this->assertFalse($diff->hasBlockingChanges());
    }
}
