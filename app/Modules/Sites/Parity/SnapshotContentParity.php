<?php

namespace App\Modules\Sites\Parity;

use App\Modules\Seo\Baseline\HtmlPageParser;
use App\Modules\Seo\Baseline\PageSnapshot;
use App\Modules\Seo\Baseline\Snapshot;
use Closure;

/**
 * P-445: holds the storefront against the production snapshot on what a person sees and {@see SnapshotParity} does not
 * look at - the `<h1>` of EVERY page, the `og:`/`twitter:` card, and the outline of `<h2>`/`<h3>` headings.
 *
 * **Why these three and not more.** The aim is not "compare everything" but to stop being blind to what a reader or a
 * messenger shows: the heading is what the page says first, the card is what a shared link unfolds into, and the
 * outline of headings is the cheapest *structural* trace of a block that is there or is not. The page text is never
 * compared word for word - the storefront is rewritten, not copied, and a comparison of HTML would drown the signal in
 * noise. A heading that production has and we lack (or the other way round) is a block, said once, by name.
 *
 * **A field the snapshot did not record is not a field the page lacks.** A snapshot taken before P-445 has no `og` and no
 * `headings` (null in {@see PageSnapshot}); such a page is counted in `notRecorded` for that
 * field and never compared - "nobody looked" must not read as "production prints nothing", or every card of our own
 * would show as richer than a production that was never asked. A recorded empty (`[]`) IS compared. `h1` was in the
 * snapshot from the first day, so it is compared on every 200 page of any snapshot.
 *
 * **What is compared exactly.** The `h1`, and every card tag's value, character for character after whitespace is
 * collapsed - except the pictures (`og:image`, `twitter:image`): production's file is in `wa-data`, ours in `storage`,
 * so only whether the page has one is compared. An address of our own host is read as production's before comparing
 * (`og:url`). A heading is compared as a multiset of its texts, per level, so the order of blocks does not count.
 *
 * Only pages that production answered with 200 and the storefront answers with 200 are compared here; an address
 * the storefront does not answer is {@see SnapshotParity}'s `unanswered`, counted apart.
 */
final class SnapshotContentParity
{
    /** Tags whose presence, not value, is compared: the file is not the same file on the two sites. */
    public const PRESENCE_ONLY = ['og:image', 'twitter:image'];

    /**
     * @param  Closure(string): array{status: int, location: ?string, body: string}  $fetch
     */
    public function __construct(private readonly Closure $fetch, private readonly HtmlPageParser $parser = new HtmlPageParser) {}

    public function run(Snapshot $snapshot, string $ourRoot): ContentParityResult
    {
        $theirRoot = $this->origin($snapshot->sourceUrl);
        $pages = [];
        $unanswered = [];
        $notRecordedCard = 0;
        $notRecordedHeadings = 0;
        $compared = 0;

        foreach ($snapshot->pages as $expected) {
            if ($expected->status !== 200) {
                continue;
            }
            $path = substr($expected->url, strlen($theirRoot));
            $got = ($this->fetch)($path);
            if ($got['status'] !== 200) {
                $unanswered[] = $path;

                continue;
            }
            $compared++;
            $ours = $this->parser->parse($got['body']);

            $h1 = $ours['h1'] !== $expected->h1 ? [$expected->h1, $ours['h1']] : null;

            $card = null;
            if ($expected->og === null) {
                $notRecordedCard++;
            } else {
                $card = $this->card($expected->og, $ours['og'], $ourRoot, $theirRoot);
            }

            $headings = null;
            if ($expected->headings === null) {
                $notRecordedHeadings++;
            } else {
                $headings = $this->outline($expected->headings, $ours['headings']);
            }

            $pages[] = [
                'path' => $path,
                'kind' => ParityResult::kind($path),
                'h1' => $h1,
                'card' => $card,
                'headings' => $headings,
                'text_length' => [$expected->textLength, $ours['text_length']],
            ];
        }

        return new ContentParityResult(total: count($snapshot->pages), compared: $compared, pages: $pages, unanswered: $unanswered, cardNotRecorded: $notRecordedCard, headingsNotRecorded: $notRecordedHeadings);
    }

    /**
     * @param  array<string, list<string>>  $theirs
     * @param  array<string, list<string>>  $ours
     * @return array{missing: list<string>, extra: list<string>, differs: array<string, array{0: list<string>, 1: list<string>}>}
     */
    private function card(array $theirs, array $ours, string $ourRoot, string $theirRoot): array
    {
        $ours = array_map(fn (array $values) => array_map(fn (string $value) => $this->swapRoot($value, $ourRoot, $theirRoot), $values), $ours);
        $missing = array_values(array_diff(array_keys($theirs), array_keys($ours)));
        $extra = array_values(array_diff(array_keys($ours), array_keys($theirs)));
        $differs = [];
        foreach (array_intersect(array_keys($theirs), array_keys($ours)) as $key) {
            if (in_array($key, self::PRESENCE_ONLY, true)) {
                continue;
            }
            $a = $theirs[$key];
            $b = $ours[$key];
            sort($a, SORT_STRING);
            sort($b, SORT_STRING);
            if ($a !== $b) {
                $differs[$key] = [$a, $b];
            }
        }

        return ['missing' => $missing, 'extra' => $extra, 'differs' => $differs];
    }

    /**
     * The outline of `<h2>`/`<h3>` headings of the two pages, matched as a multiset.
     *
     * A heading counts as the same block when its text is the same after the case, the spaces and a trailing colon or
     * full stop are set aside - production prints "Ціна прокату:" as `<h3>`, we print "Ціна прокату" as `<h2>`, and that
     * is one block that moved a level, not a block lost and a block gained. Pass one takes away the pairs equal at the
     * same level; pass two pairs what is left across levels and reports it as `relevelled`; what is left after both is
     * a block only one side has.
     *
     * @param  array{h2: list<string>, h3: list<string>}  $theirs
     * @param  array{h2: list<string>, h3: list<string>}  $ours
     * @return array{production_only: list<array{level: string, text: string}>, ours_only: list<array{level: string, text: string}>, relevelled: list<array{text: string, production: string, ours: string}>}
     */
    private function outline(array $theirs, array $ours): array
    {
        $flatten = function (array $outline): array {
            $items = [];
            foreach (['h2', 'h3'] as $level) {
                foreach ($outline[$level] as $text) {
                    $items[] = ['level' => $level, 'text' => $text, 'key' => $this->key($text)];
                }
            }

            return $items;
        };
        $left = $flatten($theirs);
        $right = $flatten($ours);

        foreach ($left as $i => $item) {
            foreach ($right as $j => $other) {
                if ($item['level'] === $other['level'] && $item['key'] === $other['key']) {
                    unset($left[$i], $right[$j]);
                    break;
                }
            }
        }
        $relevelled = [];
        foreach ($left as $i => $item) {
            foreach ($right as $j => $other) {
                if ($item['key'] === $other['key']) {
                    $relevelled[] = ['text' => $item['text'], 'production' => $item['level'], 'ours' => $other['level']];
                    unset($left[$i], $right[$j]);
                    break;
                }
            }
        }
        $strip = fn (array $items) => array_values(array_map(fn (array $item) => ['level' => $item['level'], 'text' => $item['text']], $items));

        return ['production_only' => $strip($left), 'ours_only' => $strip($right), 'relevelled' => $relevelled];
    }

    private function key(string $text): string
    {
        return rtrim(mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $text))), ": \t.");
    }

    private function origin(string $url): string
    {
        $parts = parse_url($url);

        return ($parts['scheme'] ?? 'https').'://'.($parts['host'] ?? '');
    }

    private function swapRoot(string $value, string $ours, string $theirs): string
    {
        return str_starts_with($value, $ours) ? $theirs.substr($value, strlen($ours)) : $value;
    }
}
