<?php

namespace Tests\Feature\Sites;

use App\Modules\Seo\Baseline\Snapshot;
use App\Modules\Sites\Parity\ParityResult;
use App\Modules\Sites\Parity\SnapshotParity;
use Tests\TestCase;

/**
 * P-315: the parity frame also compares the SET of JSON-LD types - on category, product and the intent
 * landings, when asked, exactly: a type the snapshot has and the page lacks, or the other way round, is a
 * mismatch that names both lists. No database: the transport is a closure.
 */
class SnapshotParityTypesTest extends TestCase
{
    private const ROOT = 'https://prokat.mandrivnyk.kiev.ua';

    /** @param list<string> $types */
    private function page(string $path, array $types): array
    {
        return [
            'url' => self::ROOT.$path, 'status' => 200, 'redirect_to' => null, 'canonical' => self::ROOT.$path,
            'hreflang' => [], 'title' => 't', 'meta_description' => 'd', 'h1' => 'x',
            'json_ld_types' => $types, 'noindex' => false, 'text_length' => 1,
        ];
    }

    /** @param array<string, list<string>> $expected path => the snapshot's types */
    private function snapshot(array $expected): Snapshot
    {
        return Snapshot::fromJson((string) json_encode([
            'captured_at' => '2026-09-22', 'robots_txt_hash' => null, 'source_url' => self::ROOT.'/',
            'pages' => array_map(fn (string $path) => $this->page($path, $expected[$path]), array_keys($expected)),
        ]));
    }

    /** @param list<string> $types */
    private function html(string $path, array $types): string
    {
        $scripts = implode('', array_map(fn (string $type) => '<script type="application/ld+json">'.json_encode(['@context' => 'https://schema.org', '@type' => $type]).'</script>', $types));

        return '<html><head><title>t</title><meta name="description" content="d"><link rel="canonical" href="http://ours'.$path.'">'.$scripts.'</head><body></body></html>';
    }

    /**
     * @param  array<string, list<string>>  $expected
     * @param  array<string, list<string>>  $served
     */
    private function parity(array $expected, array $served, bool $withTypes = true): ParityResult
    {
        $fetch = fn (string $path) => ['status' => 200, 'location' => null, 'body' => $this->html($path, $served[$path])];

        return (new SnapshotParity($fetch))->run($this->snapshot($expected), 'http://ours', withTypes: $withTypes);
    }

    public function test_equal_sets_pass_whatever_the_order_and_other_kinds_are_counted_apart(): void
    {
        $expected = [
            '/category/tents/' => ['BreadcrumbList', 'ItemList'],
            '/product/tent-one/' => ['Product', 'Brand'],
            '/kontakti/' => ['Organization'],
        ];
        $result = $this->parity($expected, [
            '/category/tents/' => ['ItemList', 'BreadcrumbList'],
            '/product/tent-one/' => ['Brand', 'Product', 'Brand'],
            '/kontakti/' => ['Nothing', 'Like', 'It'],
        ]);

        $this->assertSame([], $result->mismatches);
        $this->assertSame(2, $result->typesCompared);
        $this->assertSame(1, $result->typesSkipped, 'the static page is not compared, but it is counted');
    }

    public function test_a_missing_type_and_an_extra_type_are_both_mismatches_and_name_both_lists(): void
    {
        $expected = ['/category/tents/' => ['BreadcrumbList', 'ItemList'], '/product/tent-one/' => ['Brand', 'Product']];

        $result = $this->parity($expected, [
            '/category/tents/' => ['BreadcrumbList'],
            '/product/tent-one/' => ['Brand', 'Product', 'Review'],
        ]);

        $this->assertCount(2, $result->mismatches);
        $this->assertSame(self::ROOT.'/category/tents/', $result->mismatches[0]['url']);
        $this->assertSame(['json_ld_types' => [['BreadcrumbList', 'ItemList'], ['BreadcrumbList']]], $result->mismatches[0]['fields'], 'a lost type');
        $this->assertSame(['json_ld_types' => [['Brand', 'Product'], ['Brand', 'Product', 'Review']]], $result->mismatches[1]['fields'], 'an invented type');
    }

    public function test_a_page_with_no_structured_data_at_all_is_a_mismatch(): void
    {
        $result = $this->parity(['/product/tent-one/' => ['Product']], ['/product/tent-one/' => []]);

        $this->assertSame([['Product'], []], $result->mismatches[0]['fields']['json_ld_types']);
    }

    public function test_an_intent_landing_is_a_compared_kind(): void
    {
        $result = $this->parity(['/prokat-na-vykhidni/' => ['Organization']], ['/prokat-na-vykhidni/' => ['Organization', 'WebPage']]);

        $this->assertSame(1, $result->typesCompared);
        $this->assertCount(1, $result->mismatches);
    }

    public function test_a_named_static_page_is_a_compared_kind_and_a_wrong_type_on_it_is_a_mismatch(): void
    {
        $eight = ['City', 'ContactPoint', 'Country', 'LocalBusiness', 'OfferCatalog', 'Organization', 'PostalAddress', 'Store'];
        $expected = ['/kontakti/' => $eight, '/faq/' => [...$eight, 'Answer', 'FAQPage', 'Question']];
        $run = fn (array $served, array $named) => (new SnapshotParity(fn (string $path) => ['status' => 200, 'location' => null, 'body' => $this->html($path, $served[$path])]))
            ->run($this->snapshot($expected), 'http://ours', withTypes: true, staticPages: $named);

        $ok = $run($expected, ['/kontakti/', '/faq/']);
        $this->assertSame([], $ok->mismatches);
        $this->assertSame(2, $ok->typesCompared);
        $this->assertSame([], $ok->typesBlind);

        $broken = $run(['/kontakti/' => $eight, '/faq/' => $eight], ['/kontakti/', '/faq/']);
        $this->assertCount(1, $broken->mismatches, 'the FAQ page without its FAQPage turns the run red');
        $this->assertSame(self::ROOT.'/faq/', $broken->mismatches[0]['url']);

        $unnamed = $run($expected, []);
        $this->assertSame(0, $unnamed->typesCompared);
        $this->assertSame(['static' => ['/kontakti/', '/faq/']], $unnamed->typesBlind, 'a static page the command did not name stays a named blind spot');
    }

    public function test_the_types_are_not_compared_unless_asked(): void
    {
        $result = $this->parity(['/product/tent-one/' => ['Product']], ['/product/tent-one/' => []], withTypes: false);

        $this->assertSame([], $result->mismatches);
        $this->assertSame(0, $result->typesCompared);
    }
}
