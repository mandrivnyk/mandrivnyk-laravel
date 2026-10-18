<?php

namespace Tests\Feature\Sites;

use App\Modules\Seo\Baseline\Snapshot;
use App\Modules\Sites\Parity\SnapshotParity;
use Tests\TestCase;

/**
 * P-347: the home page and the blog addresses are compared by title, description and JSON-LD types when the
 * caller asks (`homeAndBlog`); not asked, they stay blind as before. No database: the transport is a closure.
 */
class SnapshotParityHomeAndBlogTest extends TestCase
{
    private const ROOT = 'https://prokat.mandrivnyk.kiev.ua';

    private const PATHS = ['/', '/ru/', '/news/', '/news/a-post/', '/kontakti/'];

    private function snapshot(): Snapshot
    {
        $pages = array_map(fn (string $path) => [
            'url' => self::ROOT.$path, 'status' => 200, 'redirect_to' => null, 'canonical' => self::ROOT.$path,
            'hreflang' => [], 'title' => 'Title '.$path, 'meta_description' => 'Description '.$path, 'h1' => 'x',
            'json_ld_types' => ['WebSite'], 'noindex' => false, 'text_length' => 1,
        ], self::PATHS);

        return Snapshot::fromJson((string) json_encode(['captured_at' => '2026-09-22', 'robots_txt_hash' => null, 'source_url' => self::ROOT.'/', 'pages' => $pages]));
    }

    /** @param array<string, array{0: string, 1: string}> $override path => [title, type] */
    private function parity(bool $homeAndBlog, array $override = [], ?array $typesBlind = null): \App\Modules\Sites\Parity\ParityResult
    {
        $fetch = function (string $path) use ($override): array {
            [$title, $type] = $override[$path] ?? ['Title '.$path, 'WebSite'];
            $body = '<html><head><title>'.$title.'</title><meta name="description" content="Description '.$path.'">'
                .'<link rel="canonical" href="http://ours'.$path.'"><script type="application/ld+json">'
                .json_encode(['@context' => 'https://schema.org', '@type' => $type]).'</script></head><body></body></html>';

            return ['status' => 200, 'location' => null, 'body' => $body];
        };

        return (new SnapshotParity($fetch))->run($this->snapshot(), 'http://ours', withText: true, withTypes: true, homeAndBlog: $homeAndBlog, knownTypesBlind: $typesBlind);
    }

    public function test_not_asked_they_stay_blind_and_asked_they_are_compared_but_the_posts_types(): void
    {
        $blind = $this->parity(false);
        $this->assertSame([2, 2], [count($blind->blind['home']), count($blind->blind['blog'])]);
        $this->assertSame([0, 5], [$blind->textCompared, $blind->textSkipped]);
        $this->assertSame([0, 5], [$blind->typesCompared, $blind->typesSkipped]);

        $asked = $this->parity(true);
        $this->assertSame([], $asked->blind['home'] ?? []);
        $this->assertSame([], $asked->blind['blog'] ?? []);
        $this->assertSame([4, 1], [$asked->textCompared, $asked->textSkipped]);
        $this->assertSame([3, 2], [$asked->typesCompared, $asked->typesSkipped], 'home, ru home and the blog index; not the post, not the static page');
        $this->assertSame(['blog' => ['/news/a-post/'], 'static' => ['/kontakti/']], $asked->typesBlind);
        $this->assertSame([], $asked->mismatches);
    }

    public function test_a_wrong_home_title_or_blog_title_or_index_type_is_an_unexplained_mismatch_and_a_posts_type_is_not_looked_at(): void
    {
        $home = $this->parity(true, ['/' => ['Another title', 'WebSite']]);
        $this->assertCount(1, $home->mismatches);
        $this->assertSame(['title'], array_keys($home->mismatches[0]['fields']));

        $post = $this->parity(true, ['/news/a-post/' => ['Another title', 'WebSite']]);
        $this->assertCount(1, $post->mismatches);
        $this->assertSame(['title'], array_keys($post->mismatches[0]['fields']));

        $index = $this->parity(true, ['/news/' => ['Title /news/', 'Article']]);
        $this->assertCount(1, $index->mismatches);
        $this->assertSame(['json_ld_types'], array_keys($index->mismatches[0]['fields']));

        $this->assertSame([], $this->parity(true, ['/news/a-post/' => ['Title /news/a-post/', 'Article']])->mismatches, 'the types of a post are the named blind zone');
        $this->assertSame([], $this->parity(false, ['/' => ['Another title', 'WebSite']])->mismatches, 'not asked, nobody looks');
    }

    public function test_the_blind_zone_of_the_types_is_pinned_by_class_and_count(): void
    {
        $pinned = ['blog' => [1, 'r', '2026-10-18'], 'static' => [1, 'r', '2026-10-18']];
        $this->assertTrue($this->parity(true, [], $pinned)->clean());

        $unlisted = $this->parity(true, [], ['static' => [1, 'r', '2026-10-18']]);
        $this->assertSame(['blog' => ['expected' => 0, 'actual' => 1]], $unlisted->typesBlindDrift, 'a class dropped from the list while its pages are still not compared');
        $this->assertFalse($unlisted->clean());

        $more = $this->parity(true, [], ['blog' => [2, 'r', '2026-10-18'], 'static' => [1, 'r', '2026-10-18']]);
        $this->assertSame(['blog' => ['expected' => 2, 'actual' => 1]], $more->typesBlindDrift);
        $this->assertFalse($more->clean());
    }
}
