<?php

namespace App\Modules\Seo\Baseline;

use DOMDocument;

/**
 * Parses one sitemap XML document: either a plain `<urlset>` of pages, or a
 * `<sitemapindex>` that points at further sitemap files.
 */
class SitemapParser
{
    /**
     * @return array{type: 'urlset'|'sitemapindex', locations: list<string>}
     */
    public function parse(string $xml): array
    {
        if (trim($xml) === '') {
            return ['type' => 'urlset', 'locations' => []];
        }

        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $loaded = $document->loadXML($xml);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if (! $loaded || $document->documentElement === null) {
            return ['type' => 'urlset', 'locations' => []];
        }

        $isIndex = strtolower($document->documentElement->localName ?? '') === 'sitemapindex';

        $locations = [];
        foreach ($document->getElementsByTagName('loc') as $node) {
            $value = trim($node->textContent);
            if ($value !== '') {
                $locations[] = $value;
            }
        }

        return [
            'type' => $isIndex ? 'sitemapindex' : 'urlset',
            'locations' => $locations,
        ];
    }
}
