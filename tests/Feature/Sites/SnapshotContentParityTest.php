<?php

namespace Tests\Feature\Sites;

use App\Modules\Seo\Baseline\HtmlPageParser;
use App\Modules\Seo\Baseline\Snapshot;
use App\Modules\Sites\Parity\ContentParityResult;
use App\Modules\Sites\Parity\SnapshotContentParity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-445: the parity frame also holds the `h1` of EVERY page, the og/twitter card and the heading outline.
 *
 * The method: the snapshot is made of the storefront's own page (through the same parser the crawl uses), so the
 * unchanged copy must be clean - and then ONE thing in it is changed to what production printed, and the comparison
 * must go red on exactly that. A comparison that is green on the copy and red on every change is a comparison that works.
 */
class SnapshotContentParityTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    private const THEIRS = 'https://prokat.mandrivnyk.kiev.ua';

    private function ours(string $path): array
    {
        $response = $this->get($this->at($path));

        return ['status' => $response->getStatusCode(), 'location' => $response->headers->get('Location'), 'body' => (string) $response->getContent()];
    }

    /**
     * The snapshot record of a page the storefront serves, the way production would have recorded it: our host read as theirs.
     *
     * @param  array<string, mixed>  $change  fields to replace in the record
     * @param  list<string>  $drop  fields to take out altogether (a snapshot of before P-445)
     */
    private function record(string $path, array $change = [], array $drop = []): array
    {
        $root = 'http://'.config('sites.prokat.host');
        $parsed = (new HtmlPageParser)->parse($this->ours($path)['body']);
        $og = array_map(fn (array $values) => array_map(fn (string $v) => str_starts_with($v, $root) ? self::THEIRS.substr($v, strlen($root)) : $v, $values), $parsed['og']);

        $record = [
            'url' => self::THEIRS.$path, 'status' => 200, 'redirect_to' => null, 'canonical' => null, 'hreflang' => [],
            'title' => $parsed['title'], 'meta_description' => $parsed['meta_description'], 'h1' => $parsed['h1'],
            'json_ld_types' => [], 'noindex' => false, 'text_length' => 1, 'og' => $og, 'headings' => $parsed['headings'],
        ];
        $record = array_replace($record, $change);
        foreach ($drop as $field) {
            unset($record[$field]);
        }

        return $record;
    }

    /** @param list<array<string, mixed>> $records */
    private function compare(array $records): ContentParityResult
    {
        $snapshot = Snapshot::fromJson((string) json_encode(['captured_at' => 'x', 'robots_txt_hash' => null, 'source_url' => self::THEIRS.'/', 'pages' => $records]));

        return (new SnapshotContentParity(fn (string $path) => $this->ours($path)))->run($snapshot, 'http://'.config('sites.prokat.host'));
    }

    private function page(ContentParityResult $result): array
    {
        $this->assertCount(1, $result->pages);

        return $result->pages[0];
    }

    public function test_a_snapshot_made_of_the_page_itself_is_clean_for_a_product_and_a_category(): void
    {
        $this->product('tent-one');
        $this->category('tents');

        $result = $this->compare([$this->record('/product/tent-one/'), $this->record('/category/tents/')]);

        $this->assertSame(2, $result->compared);
        $this->assertTrue($result->clean(), json_encode($result->differing(), JSON_UNESCAPED_UNICODE));
        $this->assertSame(0, $result->cardNotRecorded);
        $this->assertNotSame([], (new HtmlPageParser)->parse($this->ours('/product/tent-one/')['body'])['og'], 'the copy is not clean because there was nothing to compare');
    }

    public function test_a_product_whose_og_title_production_printed_without_the_words_for_rent_goes_red(): void
    {
        $this->product('mask');
        $record = $this->record('/product/mask/');
        $record['og']['og:title'] = ['Маска дитяча Alpine pro Skyfall'];

        $page = $this->page($this->compare([$record]));

        $this->assertSame('words', ContentParityResult::verdict($page));
        $this->assertSame(['og:title'], array_keys($page['card']['differs']));
        $this->assertSame('Маска дитяча Alpine pro Skyfall', $page['card']['differs']['og:title'][0][0]);
        $this->assertNotSame('Маска дитяча Alpine pro Skyfall', $page['card']['differs']['og:title'][1][0]);
        $this->assertSame([], $page['card']['missing']);
        $this->assertSame([], $page['card']['extra']);
    }

    public function test_the_h1_of_a_page_that_is_not_a_landing_is_compared(): void
    {
        $this->product('mask');

        $page = $this->page($this->compare([$this->record('/product/mask/', ['h1' => 'Another h1'])]));

        $this->assertSame(['Another h1', 'Товар mask'], $page['h1']);
        $this->assertTrue(ContentParityResult::differs($page));
    }

    public function test_a_card_tag_production_has_and_we_lack_makes_us_poorer_and_the_other_way_richer(): void
    {
        $this->product('mask');
        $poorer = $this->record('/product/mask/');
        $poorer['og']['og:video'] = ['https://example.test/v'];
        $richer = $this->record('/product/mask/');
        unset($richer['og']['og:title']);

        $this->assertSame('poorer', ContentParityResult::verdict($this->page($this->compare([$poorer]))));
        $this->assertSame(['og:video'], $this->page($this->compare([$poorer]))['card']['missing']);
        $this->assertSame('richer', ContentParityResult::verdict($this->page($this->compare([$richer]))));
        $this->assertSame(['og:title'], $this->page($this->compare([$richer]))['card']['extra']);
    }

    public function test_the_picture_is_compared_by_presence_not_by_file(): void
    {
        $this->category('tents');
        $other = $this->record('/category/tents/');
        $other['og']['og:image'] = ['https://prokat.mandrivnyk.kiev.ua/wa-data/public/shop/other.jpg'];
        $this->assertTrue($this->compare([$other])->clean(), 'another file is the same fact: there is a picture');

        $none = $this->record('/category/tents/');
        unset($none['og']['og:image']);
        $this->assertSame(['og:image'], $this->page($this->compare([$none]))['card']['extra'], 'we print a picture and production did not: richer');
    }

    /**
     * The outline of a page of a fixed body: no database, the headings are exactly the ones named.
     *
     * @param  array{h2: list<string>, h3: list<string>}  $theirs
     * @param  array{h2: list<string>, h3: list<string>}  $ours
     */
    private function outline(array $theirs, array $ours): array
    {
        $body = '<html><body><h1>Page</h1>';
        foreach ($ours['h2'] as $text) {
            $body .= "<h2>{$text}</h2>";
        }
        foreach ($ours['h3'] as $text) {
            $body .= "<h3>{$text}</h3>";
        }
        $body .= '</body></html>';
        $snapshot = Snapshot::fromJson((string) json_encode(['captured_at' => 'x', 'robots_txt_hash' => null, 'source_url' => self::THEIRS.'/', 'pages' => [
            ['url' => self::THEIRS.'/page/', 'status' => 200, 'h1' => 'Page', 'og' => [], 'headings' => $theirs],
        ]]));
        $result = (new SnapshotContentParity(fn () => ['status' => 200, 'location' => null, 'body' => $body]))->run($snapshot, 'http://ours.test');

        return $result->pages[0];
    }

    public function test_a_heading_production_has_and_we_lack_is_named_and_so_is_the_one_only_we_have(): void
    {
        $page = $this->outline(
            ['h2' => ['Kept', 'Порівняння наметів (палаток) у прокаті', 'Порівняння наметів (палаток) у прокаті'], 'h3' => ['Only in production h3']],
            ['h2' => ['Kept', 'Only ours'], 'h3' => []],
        );

        $this->assertSame([
            ['level' => 'h2', 'text' => 'Порівняння наметів (палаток) у прокаті'],
            ['level' => 'h2', 'text' => 'Порівняння наметів (палаток) у прокаті'],
            ['level' => 'h3', 'text' => 'Only in production h3'],
        ], $page['headings']['production_only'], 'a multiset: twice is twice');
        $this->assertSame([['level' => 'h2', 'text' => 'Only ours']], $page['headings']['ours_only']);
        $this->assertSame('both', ContentParityResult::verdict($page));
    }

    public function test_the_same_block_one_level_down_and_with_a_colon_is_a_moved_block_not_a_lost_one(): void
    {
        $page = $this->outline(['h2' => [], 'h3' => ['Ціна прокату:']], ['h2' => ['Ціна прокату'], 'h3' => []]);

        $this->assertSame([], $page['headings']['production_only']);
        $this->assertSame([], $page['headings']['ours_only']);
        $this->assertSame([['text' => 'Ціна прокату:', 'production' => 'h3', 'ours' => 'h2']], $page['headings']['relevelled']);
        $this->assertSame('words', ContentParityResult::verdict($page));
    }

    public function test_equal_headings_at_equal_levels_pair_before_levels_are_forgiven(): void
    {
        $page = $this->outline(['h2' => ['Prices'], 'h3' => ['Prices']], ['h2' => ['Prices'], 'h3' => []]);

        $this->assertSame([['level' => 'h3', 'text' => 'Prices']], $page['headings']['production_only']);
        $this->assertSame([], $page['headings']['relevelled']);
    }

    public function test_the_order_of_blocks_does_not_count(): void
    {
        $this->category('tents');
        $record = $this->record('/category/tents/');
        $record['headings']['h2'] = array_reverse($record['headings']['h2']);
        $record['headings']['h3'] = array_reverse($record['headings']['h3']);

        $this->assertTrue($this->compare([$record])->clean());
    }

    public function test_a_snapshot_without_the_fields_is_not_compared_on_them_and_says_so(): void
    {
        $this->product('mask');
        $old = $this->record('/product/mask/', drop: ['og', 'headings']);

        $result = $this->compare([$old]);

        $this->assertTrue($result->clean(), 'no record is not a record of nothing: nothing is richer than a production nobody asked');
        $this->assertSame(1, $result->cardNotRecorded);
        $this->assertSame(1, $result->headingsNotRecorded);
        $this->assertNull($result->pages[0]['card']);
        $this->assertNull($result->pages[0]['headings']);
    }

    public function test_a_recorded_empty_card_is_a_record_and_every_tag_of_ours_is_then_extra(): void
    {
        $this->product('mask');
        $recordedEmpty = $this->record('/product/mask/', ['og' => [], 'headings' => ['h2' => [], 'h3' => []]]);

        $result = $this->compare([$recordedEmpty]);

        $this->assertSame(0, $result->cardNotRecorded);
        $this->assertSame('richer', ContentParityResult::verdict($this->page($result)));
        $this->assertContains('og:title', $this->page($result)['card']['extra']);
    }

    public function test_a_page_the_storefront_does_not_answer_is_counted_apart_and_a_non_200_one_is_left_to_the_frame(): void
    {
        $gone = ['url' => self::THEIRS.'/product/nothing/', 'status' => 200, 'h1' => 'x', 'og' => [], 'headings' => ['h2' => [], 'h3' => []]];
        $moved = ['url' => self::THEIRS.'/old/', 'status' => 301, 'redirect_to' => self::THEIRS.'/new/'];

        $result = $this->compare([$gone, $moved]);

        $this->assertSame(0, $result->compared);
        $this->assertSame(['/product/nothing/'], $result->unanswered);
    }

    public function test_the_command_goes_red_on_the_og_title_and_green_on_the_copy(): void
    {
        $this->product('mask');
        $file = tempnam(sys_get_temp_dir(), 'p445-').'.json';
        $write = fn (array $record) => file_put_contents($file, json_encode(['captured_at' => 'x', 'robots_txt_hash' => null, 'source_url' => self::THEIRS.'/', 'pages' => [$record]]));

        try {
            $write($this->record('/product/mask/'));
            $this->artisan('sites:snapshot:content', ['--snapshot' => $file])->expectsOutputToContain('pages that differ: 0 of 1')->assertExitCode(0);

            $changed = $this->record('/product/mask/');
            $changed['og']['og:title'] = ['Маска дитяча Alpine pro Skyfall'];
            $write($changed);
            $this->artisan('sites:snapshot:content', ['--snapshot' => $file, '--list' => true])
                ->expectsOutputToContain('card tag og:title differs: product 1')
                ->expectsOutputToContain('pages that differ: 1 of 1')
                ->assertExitCode(1);
        } finally {
            @unlink($file);
        }
    }
}
