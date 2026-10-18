<?php

namespace Tests\Feature\Sites;

use App\Modules\Seo\Baseline\Snapshot;
use App\Modules\Sites\Parity\KnownAddressGaps;
use App\Modules\Sites\Parity\KnownSnapshotDivergences;
use App\Modules\Sites\Parity\ParityResult;
use App\Modules\Sites\Parity\SnapshotParity;
use Tests\TestCase;

/**
 * P-323: the counters of the parity run that were bare numbers - our value of a listed divergence, the unanswered
 * and the extra addresses, the pages not compared - are bound to named lists that turn red both ways.
 * No database: the transport is a closure.
 */
class SnapshotParityGapsTest extends TestCase
{
    private const ROOT = 'https://prokat.mandrivnyk.kiev.ua';

    private const PRODUCT = '/product/tent-one/';

    /** @param array<string, mixed> $over */
    private function page(string $path, int $status = 200, array $over = []): array
    {
        return array_merge([
            'url' => self::ROOT.$path, 'status' => $status, 'redirect_to' => $status === 301 ? self::ROOT.'/' : null,
            'canonical' => $status === 200 ? self::ROOT.$path : null,
            'hreflang' => [], 'title' => 'The title', 'meta_description' => 'The description', 'h1' => 'x',
            'json_ld_types' => [], 'noindex' => false, 'text_length' => 1,
        ], $over);
    }

    /** @param list<array<string, mixed>> $pages */
    private function snapshot(array $pages): Snapshot
    {
        return Snapshot::fromJson((string) json_encode([
            'captured_at' => '2026-09-22', 'robots_txt_hash' => null, 'source_url' => self::ROOT.'/', 'pages' => $pages,
        ]));
    }

    /**
     * @param  array<string, string>  $titles  path => the title we print; a path that is not here answers 404
     * @param  array<string, mixed>  $named  the named lists, by the parameter of run()
     */
    private function compare(Snapshot $snapshot, array $titles, array $named = [], array $known = [], array $served = []): ParityResult
    {
        $fetch = function (string $path) use ($titles): array {
            if (! isset($titles[$path])) {
                return ['status' => 404, 'location' => null, 'body' => ''];
            }

            if ($titles[$path] === '301') {
                return ['status' => 301, 'location' => 'http://ours/', 'body' => ''];
            }

            return ['status' => 200, 'location' => null, 'body' => '<html><head><title>'.$titles[$path].'</title><meta name="description" content="The description">'
                .'<link rel="canonical" href="http://ours'.$path.'"></head><body></body></html>'];
        };

        return (new SnapshotParity($fetch))->run($snapshot, 'http://ours', true, $served, false, $known, ...$named);
    }

    private function product(): Snapshot
    {
        return $this->snapshot([$this->page(self::PRODUCT)]);
    }

    public function test_a_row_that_pins_our_value_holds_only_while_our_value_is_that_one(): void
    {
        $pinned = [self::PRODUCT => [['title'], 'a reason', KnownSnapshotDivergences::fingerprint(['title' => 'Our title'])]];

        $same = $this->compare($this->product(), [self::PRODUCT => 'Our title'], known: $pinned);
        $this->assertSame([], $same->mismatches);
        $this->assertCount(1, $same->known);
        $this->assertTrue($same->clean());

        $third = $this->compare($this->product(), [self::PRODUCT => 'A third title, neither ours nor the snapshot'], known: $pinned);
        $this->assertCount(1, $third->mismatches, 'the same address, the same set of fields, another text of ours');
        $this->assertSame([], $third->known);
        $this->assertSame([], $third->stale, 'it is one red thing, not two');
        $this->assertArrayHasKey('pinned', $third->mismatches[0]);
        $this->assertFalse($third->clean());
    }

    public function test_a_row_without_a_fingerprint_is_still_matched_by_the_fields_alone(): void
    {
        $result = $this->compare($this->product(), [self::PRODUCT => 'Whatever we print'], known: [self::PRODUCT => [['title'], 'a reason']]);

        $this->assertSame([], $result->mismatches);
        $this->assertTrue($result->clean(), 'the older shape of a row keeps working; the list of today is held to the pinned shape below');
    }

    public function test_every_row_of_the_list_of_today_pins_our_value(): void
    {
        foreach (KnownSnapshotDivergences::all() as $path => $row) {
            $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $row[2] ?? '', $path);
        }
    }

    public function test_the_fingerprint_does_not_depend_on_the_order_it_is_given_in(): void
    {
        $this->assertSame(
            KnownSnapshotDivergences::fingerprint(['title' => 'a', 'hreflang' => ['uk' => 'u', 'ru' => 'r']]),
            KnownSnapshotDivergences::fingerprint(['hreflang' => ['ru' => 'r', 'uk' => 'u'], 'title' => 'a']),
        );
        $this->assertNotSame(KnownSnapshotDivergences::fingerprint(['title' => 'a']), KnownSnapshotDivergences::fingerprint(['title' => 'b']));
    }

    public function test_an_unanswered_address_is_unexplained_until_it_is_named(): void
    {
        $snapshot = $this->product();
        $none = $this->compare($snapshot, [], ['knownUnanswered' => []]);
        $this->assertSame([self::PRODUCT], $none->unansweredUnexplained);
        $this->assertFalse($none->clean());

        $named = $this->compare($snapshot, [], ['knownUnanswered' => [self::PRODUCT => ['created on production after the dump', '2026-10-17']]]);
        $this->assertSame([], $named->unansweredUnexplained);
        $this->assertSame([self::PRODUCT => ['created on production after the dump', '2026-10-17']], $named->unansweredKnown);
        $this->assertTrue($named->clean());

        $notJudged = $this->compare($snapshot, []);
        $this->assertSame([self::PRODUCT], $notJudged->unanswered, 'listed as ever');
        $this->assertSame([], $notJudged->unansweredUnexplained, 'and not judged when no list was passed');
    }

    public function test_a_named_unanswered_row_that_is_answered_now_turns_the_run_red(): void
    {
        $row = [self::PRODUCT => ['created on production after the dump', '2026-10-17']];
        $result = $this->compare($this->product(), [self::PRODUCT => 'The title'], ['knownUnanswered' => $row]);

        $this->assertSame([], $result->unanswered);
        $this->assertSame($row, $result->unansweredStale);
        $this->assertFalse($result->clean());
    }

    public function test_an_extra_address_is_unexplained_until_it_is_named_and_a_stale_row_is_red(): void
    {
        $answers = [self::PRODUCT => 'The title'];
        $post = '/news/a-new-post/';

        $unlisted = $this->compare($this->product(), $answers, ['knownExtra' => []], served: [$post]);
        $this->assertSame([$post], $unlisted->extraUnexplained);
        $this->assertFalse($unlisted->clean());

        $row = [$post => ['created after the snapshot', '2026-10-17']];
        $named = $this->compare($this->product(), $answers, ['knownExtra' => $row], served: [$post]);
        $this->assertSame($row, $named->extraKnown);
        $this->assertTrue($named->clean());

        $gone = $this->compare($this->product(), $answers, ['knownExtra' => $row], served: []);
        $this->assertSame($row, $gone->extraStale);
        $this->assertFalse($gone->clean());
    }

    public function test_the_pages_not_compared_are_named_by_class_and_the_count_of_a_class_is_pinned(): void
    {
        $snapshot = $this->snapshot([
            $this->page('/'), $this->page('/ru/'),
            $this->page('/news/a-post/'), $this->page('/turistichniy-prokat-mandrivnyk/a-post/'),
            $this->page('/kontakti/'), $this->page('/ru/contact/'), $this->page('/faq/'),
            $this->page(self::PRODUCT),
            $this->page('/ua/', 301), $this->page('/missing-probe/', 404),
        ]);
        $answers = ['/ua/' => '301'];
        foreach (['/', '/ru/', '/news/a-post/', '/turistichniy-prokat-mandrivnyk/a-post/', '/kontakti/', '/ru/contact/', '/faq/', self::PRODUCT] as $path) {
            $answers[$path] = 'The title';
        }
        $pinned = [
            KnownAddressGaps::CLASS_HOME => [2, 'r', '2026-10-17'],
            KnownAddressGaps::CLASS_BLOG => [2, 'r', '2026-10-17'],
            KnownAddressGaps::CLASS_STATIC => [3, 'r', '2026-10-17'],
        ];

        $result = $this->compare($snapshot, $answers, ['knownBlind' => $pinned]);

        $this->assertSame(['/', '/ru/'], $result->blind['home']);
        $this->assertSame(['/news/a-post/', '/turistichniy-prokat-mandrivnyk/a-post/'], $result->blind['blog']);
        $this->assertSame(['/kontakti/', '/ru/contact/', '/faq/'], $result->blind['static']);
        $this->assertSame(1, $result->textCompared);
        $this->assertSame(7, $result->textSkipped);
        $this->assertSame([['path' => '/ua/', 'status' => 301], ['path' => '/missing-probe/', 'status' => 404]], $result->notPages);
        $this->assertSame($result->total, $result->textCompared + $result->textSkipped + count($result->notPages) + count($result->unanswered), 'every address is in one place');
        $this->assertSame([], $result->blindDrift);
        $this->assertTrue($result->clean());

        $pinned[KnownAddressGaps::CLASS_STATIC][0] = 2;
        $drift = $this->compare($snapshot, $answers, ['knownBlind' => $pinned]);
        $this->assertSame(['static' => ['expected' => 2, 'actual' => 3]], $drift->blindDrift, 'one more static page than the list says');
        $this->assertFalse($drift->clean());

        $pinned[KnownAddressGaps::CLASS_STATIC][0] = 3;
        unset($pinned[KnownAddressGaps::CLASS_HOME]);
        $this->assertSame(['home' => ['expected' => 0, 'actual' => 2]], $this->compare($snapshot, $answers, ['knownBlind' => $pinned])->blindDrift, 'a class the list does not know is drift too');
    }

    public function test_the_lists_of_today_are_as_measured_on_2026_10_17(): void
    {
        $this->assertSame([], KnownAddressGaps::unanswered(), 'nothing is unanswered and no row is kept for the future');
        $this->assertSame([], KnownAddressGaps::extra());
        $this->assertSame([], KnownAddressGaps::notCompared(), 'P-347: home and blog are compared, no class is left blind');
        $this->assertSame(['blog' => 14], array_map(fn (array $row) => $row[0], KnownAddressGaps::typesNotCompared()), 'P-360: the static pages are compared by type now; the types stay blind on the blog posts only (no author name in our data)');
        foreach (KnownAddressGaps::typesNotCompared() as $class => [, $reason, $date]) {
            $this->assertNotSame('', $reason, $class);
            $this->assertSame('2026-10-18', $date, $class);
        }
        foreach (KnownAddressGaps::notCompared() as $class => [, $reason, $date]) {
            $this->assertNotSame('', $reason, $class);
            $this->assertSame('2026-10-17', $date, $class);
        }
    }
}
