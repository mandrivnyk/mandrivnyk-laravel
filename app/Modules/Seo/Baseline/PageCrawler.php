<?php

namespace App\Modules\Seo\Baseline;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Fetches one URL without following redirects and turns the response into a
 * {@see PageSnapshot}. HTML fields are always parsed from whatever body came
 * back, regardless of the status code: the legacy 404 pages carry a title and
 * a noindex meta tag of their own (tests/server/seo-technical-cleanup.php),
 * and that is worth capturing too.
 */
class PageCrawler
{
    public function __construct(private readonly HtmlPageParser $parser = new HtmlPageParser) {}

    public function crawl(string $url): PageSnapshot
    {
        try {
            $response = Http::timeout(30)
                ->withOptions(['allow_redirects' => false])
                ->withHeaders(['User-Agent' => 'Mandrivnyk SEO baseline/1.0'])
                ->get($url);
        } catch (ConnectionException) {
            // Unreachable: record it as status 0 rather than aborting the whole crawl.
            return new PageSnapshot(
                url: $url,
                status: 0,
                redirectTo: null,
                canonical: null,
                hreflang: [],
                title: null,
                metaDescription: null,
                h1: null,
                jsonLdTypes: [],
                noindex: false,
                textLength: 0,
            );
        }

        $status = $response->status();
        $redirectTo = ($status >= 300 && $status < 400) ? $response->header('Location') : null;

        $fields = $this->parser->parse($response->body());

        return new PageSnapshot(
            url: $url,
            status: $status,
            redirectTo: $redirectTo === '' ? null : $redirectTo,
            canonical: $fields['canonical'],
            hreflang: $fields['hreflang'],
            title: $fields['title'],
            metaDescription: $fields['meta_description'],
            h1: $fields['h1'],
            jsonLdTypes: $fields['json_ld_types'],
            noindex: $fields['noindex'],
            textLength: $fields['text_length'],
            og: $fields['og'],
            headings: $fields['headings'],
        );
    }
}
