<?php

namespace App\Modules\Seo\Baseline;

use Illuminate\Support\Facades\Http;

/**
 * Fetches `{base}/sitemap.xml` and returns the sorted, de-duplicated list of
 * page URLs it lists. Follows one level of `<sitemapindex>` nesting, which is
 * as deep as the prokat sitemap generator ever goes (tools/seo/generate-sitemap.php
 * in the legacy repository always emits a flat `<urlset>`, but a sitemap index is
 * a normal enough shape to not choke on).
 */
class SitemapFetcher
{
    public function __construct(private readonly SitemapParser $parser = new SitemapParser) {}

    /**
     * @return list<string>
     */
    public function fetch(string $baseUrl): array
    {
        $base = rtrim($baseUrl, '/');
        $index = $this->parser->parse($this->getBody($base.'/sitemap.xml'));

        if ($index['type'] === 'urlset') {
            $locations = $index['locations'];
        } else {
            $locations = [];
            foreach ($index['locations'] as $childUrl) {
                $child = $this->parser->parse($this->getBody($childUrl));
                foreach ($child['locations'] as $location) {
                    $locations[] = $location;
                }
            }
        }

        $locations = array_values(array_unique($locations));
        sort($locations, SORT_STRING);

        return $locations;
    }

    private function getBody(string $url): string
    {
        $response = Http::timeout(30)->get($url);

        return $response->successful() ? $response->body() : '';
    }
}
