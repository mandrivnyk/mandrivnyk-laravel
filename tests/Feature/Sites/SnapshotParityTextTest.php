<?php

namespace Tests\Feature\Sites;

use App\Modules\Seo\Baseline\Snapshot;
use App\Modules\Sites\Parity\ParityResult;
use App\Modules\Sites\Parity\SnapshotParity;
use Tests\TestCase;

/**
 * P-314: the parity frame also compares `title` and `meta_description` - on category and product
 * pages, when asked, character for character. No database: the transport is a closure.
 */
class SnapshotParityTextTest extends TestCase
{
    private const ROOT = 'https://prokat.mandrivnyk.kiev.ua';

    private function page(string $path, string $title, string $description): array
    {
        return [
            'url' => self::ROOT.$path, 'status' => 200, 'redirect_to' => null, 'canonical' => self::ROOT.$path,
            'hreflang' => [], 'title' => $title, 'meta_description' => $description, 'h1' => 'x',
            'json_ld_types' => [], 'noindex' => false, 'text_length' => 1,
        ];
    }

    private function snapshot(): Snapshot
    {
        return Snapshot::fromJson((string) json_encode([
            'captured_at' => '2026-09-22', 'robots_txt_hash' => null, 'source_url' => self::ROOT.'/',
            'pages' => [
                $this->page('/category/tents/', 'Tents title', 'Tents description'),
                $this->page('/product/tent-one/', 'Tent one title', 'Tent one description'),
                $this->page('/kontakti/', 'Contacts', 'Contacts text'),
            ],
        ]));
    }

    private function html(string $path, string $title, string $description): string
    {
        return '<html><head><title>'.$title.'</title><meta name="description" content="'.$description.'">'
            .'<link rel="canonical" href="http://ours'.$path.'"></head><body></body></html>';
    }

    /** @param array<string, array{0: string, 1: string}> $served path => [title, description] */
    private function parity(array $served, bool $withText = true): ParityResult
    {
        $fetch = fn (string $path) => ['status' => 200, 'location' => null, 'body' => $this->html($path, ...$served[$path])];

        return (new SnapshotParity($fetch))->run($this->snapshot(), 'http://ours', $withText);
    }

    private function served(string $categoryTitle = 'Tents title', string $categoryDescription = 'Tents description'): array
    {
        return [
            '/category/tents/' => [$categoryTitle, $categoryDescription],
            '/product/tent-one/' => ['Tent one title', 'Tent one description'],
            '/kontakti/' => ['Whatever the contacts page says', 'Whatever'],
        ];
    }

    public function test_equal_texts_pass_and_other_kinds_are_counted_apart(): void
    {
        $result = $this->parity($this->served());

        $this->assertSame([], $result->mismatches);
        $this->assertSame(2, $result->textCompared);
        $this->assertSame(1, $result->textSkipped, 'the static page is not compared, but it is counted');
    }

    public function test_a_static_page_named_by_the_caller_is_compared_and_one_not_named_is_not(): void
    {
        $fetch = function (string $path): array {
            $served = $this->served() + [];
            [$title, $description] = $path === '/kontakti/' ? ['Contacts | Mandrivnyk', 'Contacts text'] : $served[$path];

            return ['status' => 200, 'location' => null, 'body' => $this->html($path, $title, $description)];
        };

        $named = (new SnapshotParity($fetch))->run($this->snapshot(), 'http://ours', true, staticPages: ['/kontakti/']);
        $this->assertSame(3, $named->textCompared);
        $this->assertSame(0, $named->textSkipped);
        $this->assertCount(1, $named->mismatches);
        $this->assertSame(['Contacts', 'Contacts | Mandrivnyk'], $named->mismatches[0]['fields']['title']);
        $this->assertArrayNotHasKey('meta_description', $named->mismatches[0]['fields']);

        $unnamed = (new SnapshotParity($fetch))->run($this->snapshot(), 'http://ours', true);
        $this->assertSame([], $unnamed->mismatches);
        $this->assertSame(1, $unnamed->textSkipped);
    }

    public function test_a_different_title_is_a_mismatch_and_names_both_values(): void
    {
        $result = $this->parity($this->served(categoryTitle: 'Tents titles'));

        $this->assertCount(1, $result->mismatches);
        $this->assertSame(self::ROOT.'/category/tents/', $result->mismatches[0]['url']);
        $this->assertSame(['title'], array_keys($result->mismatches[0]['fields']));
        $this->assertSame(['Tents title', 'Tents titles'], $result->mismatches[0]['fields']['title']);
    }

    public function test_a_different_description_is_a_mismatch(): void
    {
        $result = $this->parity($this->served(categoryDescription: 'Tents description!'));

        $this->assertSame(['meta_description'], array_keys($result->mismatches[0]['fields']));
        $this->assertSame(['Tents description', 'Tents description!'], $result->mismatches[0]['fields']['meta_description']);
    }

    public function test_the_text_is_not_compared_unless_asked(): void
    {
        $result = $this->parity($this->served(categoryTitle: 'Something else entirely'), withText: false);

        $this->assertSame([], $result->mismatches);
        $this->assertSame(0, $result->textCompared);
    }

    /**
     * P-321: the six intent landings are text kinds, and the only ones whose `h1` is compared too -
     * their h1, title and description are three different texts, so a page that prints one for
     * another passes a comparison of the other two.
     */
    public function test_an_intent_landing_is_compared_on_title_description_and_h1(): void
    {
        $path = '/prokat-na-vykhidni/';
        $snapshot = Snapshot::fromJson((string) json_encode([
            'captured_at' => '2026-09-22', 'robots_txt_hash' => null, 'source_url' => self::ROOT.'/',
            'pages' => [array_merge($this->page($path, 'The title', 'The description'), ['h1' => 'The heading'])],
        ]));
        $html = fn (string $title, string $description, string $h1) => '<html><head><title>'.$title.'</title><meta name="description" content="'.$description.'">'
            .'<link rel="canonical" href="http://ours'.$path.'"></head><body><h1>'.$h1.'</h1></body></html>';
        $run = fn (string $body) => (new SnapshotParity(fn () => ['status' => 200, 'location' => null, 'body' => $body]))->run($snapshot, 'http://ours', true);

        $same = $run($html('The title', 'The description', 'The heading'));
        $this->assertSame([], $same->mismatches);
        $this->assertSame(1, $same->textCompared, 'a landing is a compared kind');

        $title = $run($html('The title', 'The description', 'The title'));
        $this->assertSame(['h1' => ['The heading', 'The title']], $title->mismatches[0]['fields'], 'the title printed as the heading is caught');
        $this->assertSame(['title'], array_keys($run($html('Another', 'The description', 'The heading'))->mismatches[0]['fields']));
        $this->assertSame(['meta_description'], array_keys($run($html('The title', 'Another', 'The heading'))->mismatches[0]['fields']));
    }

    public function test_the_h1_of_other_pages_stays_uncompared(): void
    {
        $result = $this->parity($this->served());

        $this->assertSame([], $result->mismatches, 'their h1 is "x" in the snapshot and absent in the markup, and nobody asked');
    }
}
