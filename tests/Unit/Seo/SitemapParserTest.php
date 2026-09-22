<?php

namespace Tests\Unit\Seo;

use App\Modules\Seo\Baseline\SitemapParser;
use PHPUnit\Framework\TestCase;

class SitemapParserTest extends TestCase
{
    private SitemapParser $parser;

    protected function setUp(): void
    {
        parent::setUp();
        $this->parser = new SitemapParser;
    }

    public function test_reads_locations_from_a_urlset(): void
    {
        $xml = <<<'XML'
            <?xml version="1.0" encoding="UTF-8"?>
            <urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">
                <url><loc>https://prokat.mandrivnyk.kiev.ua/</loc></url>
                <url><loc>https://prokat.mandrivnyk.kiev.ua/category/prokat-arenda-palatok-kiev/</loc></url>
            </urlset>
            XML;

        $result = $this->parser->parse($xml);

        $this->assertSame('urlset', $result['type']);
        $this->assertSame([
            'https://prokat.mandrivnyk.kiev.ua/',
            'https://prokat.mandrivnyk.kiev.ua/category/prokat-arenda-palatok-kiev/',
        ], $result['locations']);
    }

    public function test_recognizes_a_sitemapindex_and_returns_its_child_locations(): void
    {
        $xml = <<<'XML'
            <?xml version="1.0" encoding="UTF-8"?>
            <sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">
                <sitemap><loc>https://prokat.mandrivnyk.kiev.ua/sitemap-shop.xml</loc></sitemap>
                <sitemap><loc>https://prokat.mandrivnyk.kiev.ua/sitemap-blog.xml</loc></sitemap>
            </sitemapindex>
            XML;

        $result = $this->parser->parse($xml);

        $this->assertSame('sitemapindex', $result['type']);
        $this->assertSame([
            'https://prokat.mandrivnyk.kiev.ua/sitemap-shop.xml',
            'https://prokat.mandrivnyk.kiev.ua/sitemap-blog.xml',
        ], $result['locations']);
    }

    public function test_returns_no_locations_for_an_empty_document(): void
    {
        $result = $this->parser->parse('');

        $this->assertSame('urlset', $result['type']);
        $this->assertSame([], $result['locations']);
    }

    public function test_returns_no_locations_for_invalid_xml(): void
    {
        $result = $this->parser->parse('not xml at all');

        $this->assertSame('urlset', $result['type']);
        $this->assertSame([], $result['locations']);
    }
}
