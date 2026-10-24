<?php

namespace Tests\Unit\Seo;

use App\Modules\Seo\Baseline\HtmlPageParser;
use App\Modules\Seo\Baseline\PageSnapshot;
use App\Modules\Seo\Baseline\Snapshot;
use App\Modules\Seo\Baseline\SnapshotComparator;
use PHPUnit\Framework\TestCase;

/**
 * P-445: the snapshot records the og/twitter card and the h2/h3 outline - and tells "not recorded" from "recorded, none".
 */
class SocialCardAndHeadingsTest extends TestCase
{
    public function test_the_parser_reads_the_card_and_the_outline(): void
    {
        $html = <<<'HTML'
<html><head><title>T</title>
<meta property="og:title" content="  A   title ">
<meta property="og:locale:alternate" content="ru_RU"><meta property="og:locale:alternate" content="de_DE">
<meta property="og:description" content="">
<meta property="product:price:amount" content="100">
<meta name="twitter:card" content="summary_large_image">
<meta name="description" content="not a card tag"><meta property="fb:app_id" content="1">
</head><body><h1>One</h1><h2> First
 block </h2><h3>Sub</h3><h2>Second</h2><h2>  </h2><script>var x="<h2>no</h2>";</script></body></html>
HTML;

        $result = (new HtmlPageParser)->parse($html);

        $this->assertSame([
            'og:locale:alternate' => ['de_DE', 'ru_RU'],
            'og:title' => ['A title'],
            'product:price:amount' => ['100'],
            'twitter:card' => ['summary_large_image'],
        ], $result['og'], 'sorted, whitespace collapsed, the empty og:description is no tag, a plain meta is not a card');
        $this->assertSame(['h2' => ['First block', 'Second'], 'h3' => ['Sub']], $result['headings']);
    }

    public function test_a_blank_page_has_an_empty_card_and_an_empty_outline(): void
    {
        $result = (new HtmlPageParser)->parse('');

        $this->assertSame([], $result['og']);
        $this->assertSame(['h2' => [], 'h3' => []], $result['headings']);
    }

    public function test_an_old_snapshot_reads_as_null_and_is_written_back_without_the_fields(): void
    {
        $old = ['url' => 'https://x.test/a/', 'status' => 200, 'h1' => 'x', 'text_length' => 1];

        $page = PageSnapshot::fromArray($old);

        $this->assertNull($page->og);
        $this->assertNull($page->headings);
        $this->assertArrayNotHasKey('og', $page->toArray());
        $this->assertArrayNotHasKey('headings', $page->toArray());
    }

    public function test_a_recorded_empty_card_survives_the_round_trip_as_an_empty_object_not_as_null(): void
    {
        $page = PageSnapshot::fromArray(['url' => 'https://x.test/a/', 'og' => [], 'headings' => ['h2' => [], 'h3' => []]]);

        $this->assertSame([], $page->og);
        $json = (string) json_encode($page->toArray());
        $this->assertStringContainsString('"og":{}', $json);
        $again = PageSnapshot::fromArray(json_decode($json, true));
        $this->assertSame([], $again->og);
        $this->assertSame(['h2' => [], 'h3' => []], $again->headings);
    }

    private function snapshot(?array $og, ?array $headings): Snapshot
    {
        return new Snapshot('https://x.test', 'a', null, [new PageSnapshot('https://x.test/a/', 200, null, null, [], 'T', 'D', 'H', [], false, 1, $og, $headings)]);
    }

    public function test_the_comparison_names_a_changed_tag_and_a_lost_heading_and_is_blocked_by_them(): void
    {
        $before = $this->snapshot(['og:title' => ['A'], 'og:type' => ['website']], ['h2' => ['Table', 'Kept'], 'h3' => []]);
        $after = $this->snapshot(['og:title' => ['B']], ['h2' => ['Kept', 'New'], 'h3' => []]);

        $diff = (new SnapshotComparator)->compare($before, $after);

        $this->assertSame([
            ['url' => 'https://x.test/a/', 'tag' => 'og:title', 'before' => 'A', 'after' => 'B'],
            ['url' => 'https://x.test/a/', 'tag' => 'og:type', 'before' => 'website', 'after' => null],
        ], $diff->cardChanges);
        $this->assertSame([['url' => 'https://x.test/a/', 'level' => 'h2', 'text' => 'Table']], $diff->headingsLost);
        $this->assertSame([['url' => 'https://x.test/a/', 'level' => 'h2', 'text' => 'New']], $diff->headingsAdded);
        $this->assertTrue($diff->hasBlockingChanges());
    }

    public function test_a_snapshot_without_the_fields_is_never_a_change_in_either_direction(): void
    {
        $recorded = $this->snapshot(['og:title' => ['A']], ['h2' => ['X'], 'h3' => []]);
        $old = $this->snapshot(null, null);

        foreach ([[$old, $recorded], [$recorded, $old], [$old, $old]] as [$before, $after]) {
            $diff = (new SnapshotComparator)->compare($before, $after);
            $this->assertSame([], $diff->cardChanges);
            $this->assertSame([], $diff->headingsLost);
            $this->assertSame([], $diff->headingsAdded);
            $this->assertTrue($diff->isEmpty());
        }
    }
}
