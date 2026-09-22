<?php

namespace Tests\Unit\Seo;

use App\Modules\Seo\Baseline\HtmlPageParser;
use PHPUnit\Framework\TestCase;

/**
 * Covers every field of the snapshot (docs/tasks/P-03-seo-baseline.md) in
 * both directions: present and absent. No legacy counterpart — this parser
 * is new tooling, not a port.
 */
class HtmlPageParserTest extends TestCase
{
    private HtmlPageParser $parser;

    protected function setUp(): void
    {
        parent::setUp();
        $this->parser = new HtmlPageParser;
    }

    public function test_reads_every_field_from_a_full_page(): void
    {
        $html = <<<'HTML'
            <!DOCTYPE html>
            <html lang="uk-UA">
            <head>
                <title>Прокат наметів Kiev | Mandrivnyk</title>
                <meta name="description" content="Оренда наметів для походу.">
                <meta name="robots" content="index,follow">
                <link rel="canonical" href="https://prokat.mandrivnyk.kiev.ua/category/prokat-arenda-palatok-kiev/">
                <link rel="alternate" hreflang="uk" href="https://prokat.mandrivnyk.kiev.ua/category/prokat-arenda-palatok-kiev/">
                <link rel="alternate" hreflang="ru" href="https://prokat.mandrivnyk.kiev.ua/ru/category/prokat-arenda-palatok-kiev/">
                <link rel="alternate" hreflang="x-default" href="https://prokat.mandrivnyk.kiev.ua/category/prokat-arenda-palatok-kiev/">
                <script type="application/ld+json">{"@context":"https://schema.org","@type":"BreadcrumbList","itemListElement":[]}</script>
                <script type="application/ld+json">{"@context":"https://schema.org","@graph":[{"@type":"Product","name":"Намет"},{"@type":["ItemList","OfferCatalog"]}]}</script>
            </head>
            <body>
                <h1>Прокат наметів</h1>
                <p>Оренда   наметів
                для походу у Києві.</p>
                <script>console.log('ignored');</script>
                <style>.a{color:red}</style>
            </body>
            </html>
            HTML;

        $result = $this->parser->parse($html);

        $this->assertSame('https://prokat.mandrivnyk.kiev.ua/category/prokat-arenda-palatok-kiev/', $result['canonical']);
        $this->assertSame([
            'uk' => 'https://prokat.mandrivnyk.kiev.ua/category/prokat-arenda-palatok-kiev/',
            'ru' => 'https://prokat.mandrivnyk.kiev.ua/ru/category/prokat-arenda-palatok-kiev/',
            'x-default' => 'https://prokat.mandrivnyk.kiev.ua/category/prokat-arenda-palatok-kiev/',
        ], $result['hreflang']);
        $this->assertSame('Прокат наметів Kiev | Mandrivnyk', $result['title']);
        $this->assertSame('Оренда наметів для походу.', $result['meta_description']);
        $this->assertSame('Прокат наметів', $result['h1']);
        $this->assertSame(['BreadcrumbList', 'ItemList', 'OfferCatalog', 'Product'], $result['json_ld_types']);
        $this->assertFalse($result['noindex']);
        $this->assertSame(mb_strlen('Прокат наметів Оренда наметів для походу у Києві.'), $result['text_length']);
    }

    public function test_reports_null_or_empty_for_every_field_that_is_absent(): void
    {
        $html = <<<'HTML'
            <!DOCTYPE html>
            <html><head></head><body><p>Just some text.</p></body></html>
            HTML;

        $result = $this->parser->parse($html);

        $this->assertNull($result['canonical']);
        $this->assertSame([], $result['hreflang']);
        $this->assertNull($result['title']);
        $this->assertNull($result['meta_description']);
        $this->assertNull($result['h1']);
        $this->assertSame([], $result['json_ld_types']);
        $this->assertFalse($result['noindex']);
        $this->assertSame(mb_strlen('Just some text.'), $result['text_length']);
    }

    public function test_returns_the_same_empty_result_for_a_blank_body(): void
    {
        $result = $this->parser->parse('');

        $this->assertNull($result['canonical']);
        $this->assertSame([], $result['hreflang']);
        $this->assertNull($result['title']);
        $this->assertNull($result['meta_description']);
        $this->assertNull($result['h1']);
        $this->assertSame([], $result['json_ld_types']);
        $this->assertFalse($result['noindex']);
        $this->assertSame(0, $result['text_length']);
    }

    public function test_detects_noindex_regardless_of_comma_spacing(): void
    {
        $html = '<html><head><meta name="robots" content="noindex, follow"></head><body></body></html>';

        $result = $this->parser->parse($html);

        $this->assertTrue($result['noindex']);
    }

    public function test_ignores_a_malformed_json_ld_block_instead_of_failing(): void
    {
        $html = '<html><head><script type="application/ld+json">{not valid json</script></head><body></body></html>';

        $result = $this->parser->parse($html);

        $this->assertSame([], $result['json_ld_types']);
    }

    public function test_deduplicates_and_sorts_json_ld_types(): void
    {
        $html = '<html><head>'
            .'<script type="application/ld+json">{"@type":"Product"}</script>'
            .'<script type="application/ld+json">{"@type":"AggregateOffer"}</script>'
            .'<script type="application/ld+json">{"@type":"Product"}</script>'
            .'</head><body></body></html>';

        $result = $this->parser->parse($html);

        $this->assertSame(['AggregateOffer', 'Product'], $result['json_ld_types']);
    }

    public function test_normalizes_whitespace_in_title_and_h1(): void
    {
        $html = "<html><head><title>  Line one\n  Line two  </title></head><body><h1>\n  Namet   Palatok \n</h1></body></html>";

        $result = $this->parser->parse($html);

        $this->assertSame('Line one Line two', $result['title']);
        $this->assertSame('Namet Palatok', $result['h1']);
    }
}
