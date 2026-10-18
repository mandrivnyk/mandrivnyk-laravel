<?php

namespace Tests\Feature\Sites;

use App\Modules\Seo\Baseline\Snapshot;
use App\Modules\Sites\Parity\ParityResult;
use App\Modules\Sites\Parity\SnapshotParity;
use Tests\TestCase;

/**
 * P-359: the line about the JSON-LD types that are not compared says what THIS run measured - how many addresses of
 * the class are blind, how many print types here, how many have them in the snapshot - and a verdict in words,
 * from the HTML the comparison already holds. No pinned number: the day the posts print types, the verdict moves.
 * No database: the transport is a closure. P-363: the posts are compared by type, so the blind class that carries the
 * verdict here is `static` (the two pages, named to no run); the blog posts print no blind types any more.
 */
class SnapshotParityTypesVerdictTest extends TestCase
{
    private const ROOT = 'https://prokat.mandrivnyk.kiev.ua';

    /** @var list<string> fourteen posts (the blog index is compared, not blind) and two static pages */
    private function posts(): array
    {
        return array_map(fn (int $i) => "/news/post-{$i}/", range(1, 14));
    }

    private function snapshot(array $types = ['BlogPosting', 'Person']): Snapshot
    {
        $paths = ['/news/', ...$this->posts(), '/kontakti/', '/faq/'];
        $pages = array_map(fn (string $path) => [
            'url' => self::ROOT.$path, 'status' => 200, 'redirect_to' => null, 'canonical' => self::ROOT.$path,
            'hreflang' => [], 'title' => 'T', 'meta_description' => 'D', 'h1' => 'x',
            'json_ld_types' => $path === '/news/' ? [] : $types, 'noindex' => false, 'text_length' => 1,
        ], $paths);

        return Snapshot::fromJson((string) json_encode(['captured_at' => '2026-09-22', 'robots_txt_hash' => null, 'source_url' => self::ROOT.'/', 'pages' => $pages]));
    }

    /**
     * P-360: the static pages are NOT named to the run here (`staticPages: []`), so they stay a blind class, which is what the
     * assertions on `static` are about: since P-360 a static page the command names is compared by type and is no longer blind.
     *
     * @param  list<string>  $printing  paths on which we print the snapshot's types
     */
    private function measured(array $printing = [], array $theirs = ['BlogPosting', 'Person']): ParityResult
    {
        $fetch = function (string $path) use ($printing, $theirs): array {
            $ld = in_array($path, $printing, true)
                ? '<script type="application/ld+json">'.json_encode(['@context' => 'https://schema.org', '@graph' => array_map(fn (string $t) => ['@type' => $t], $theirs)]).'</script>'
                : '';

            return ['status' => 200, 'location' => null, 'body' => '<html><head><title>T</title><meta name="description" content="D"><link rel="canonical" href="http://ours'.$path.'">'.$ld.'</head><body></body></html>'];
        };

        return (new SnapshotParity($fetch))->run($this->snapshot($theirs), 'http://ours', withText: true, withTypes: true, staticPages: [], homeAndBlog: true);
    }

    public function test_the_empty_posts_read_as_empty_here_with_three_numbers(): void
    {
        config(['sites.blogs' => [['path' => 'news']]]);
        $result = $this->measured();

        $this->assertArrayNotHasKey('blog', $result->typesBlindMeasure, 'P-363: the posts are compared by type');
        $this->assertSame(['blind' => 2, 'ours' => 0, 'theirs' => 2, 'same' => 0], $result->typesBlindMeasure['static']);
        $this->assertSame('немає сліпих', $result->typesVerdict('blog')['verdict']);
        $this->assertSame('у нас порожньо', $result->typesVerdict('static')['verdict']);
        $this->assertStringContainsString('0 of 2 print types here, 2 of 2 have them in the snapshot', $result->typesVerdict('static')['line']);
    }

    public function test_one_page_that_prints_a_type_moves_the_verdict_to_one_of_two(): void
    {
        config(['sites.blogs' => [['path' => 'news']]]);
        $result = $this->measured(['/kontakti/']);

        $this->assertSame('різняться', $result->typesVerdict('static')['verdict']);
        $this->assertStringContainsString('1 of 2 print types here', $result->typesVerdict('static')['line']);
        $this->assertSame('немає сліпих', $result->typesVerdict('blog')['verdict'], 'the other class does not move');
    }

    public function test_the_class_that_came_to_agree_is_named_a_candidate(): void
    {
        config(['sites.blogs' => [['path' => 'news']]]);
        $result = $this->measured([...$this->posts(), '/kontakti/', '/faq/']);

        $this->assertSame('збігаються', $result->typesVerdict('static')['verdict']);
        $this->assertTrue($result->typesVerdict('static')['candidate']);
        $this->assertStringContainsString('кандидат на введення в порівняння', $result->typesVerdict('static')['line']);
        $this->assertFalse($this->measured()->typesVerdict('static')['candidate']);
    }

    public function test_a_class_with_nothing_blind_says_so(): void
    {
        $this->assertSame('немає сліпих', $this->measured()->typesVerdict('home')['verdict']);
    }
}
