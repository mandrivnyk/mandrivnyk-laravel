<?php

namespace App\Modules\Seo\Baseline;

use DOMDocument;
use DOMElement;
use DOMXPath;

/**
 * Reads the SEO-relevant fields out of one HTML page, the way `seo:baseline` needs them.
 *
 * Every field is optional: a page missing a tag reports null (or an empty array/false/0),
 * it never throws. Only DOMDocument is used, no HTTP client and no third-party parser.
 */
class HtmlPageParser
{
    /**
     * @return array{
     *     canonical: ?string,
     *     hreflang: array<string, string>,
     *     title: ?string,
     *     meta_description: ?string,
     *     h1: ?string,
     *     json_ld_types: list<string>,
     *     noindex: bool,
     *     text_length: int,
     * }
     */
    public function parse(string $html): array
    {
        if (trim($html) === '') {
            return $this->emptyResult();
        }

        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        // DOMDocument::loadHTML() assumes ISO-8859-1 unless told otherwise; the XML prolog
        // trick below is the standard way to force it to read the string as UTF-8.
        $loaded = $document->loadHTML(
            '<?xml encoding="UTF-8">'.$html,
            LIBXML_NOERROR | LIBXML_NOWARNING
        );
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if (! $loaded) {
            return $this->emptyResult();
        }

        $xpath = new DOMXPath($document);

        return [
            'canonical' => $this->canonical($xpath),
            'hreflang' => $this->hreflang($xpath),
            'title' => $this->title($document),
            'meta_description' => $this->metaContent($xpath, 'description'),
            'h1' => $this->h1($document),
            'json_ld_types' => $this->jsonLdTypes($document),
            'noindex' => $this->isNoindex($xpath),
            'text_length' => $this->textLength($document),
        ];
    }

    /**
     * @return array{
     *     canonical: ?string,
     *     hreflang: array<string, string>,
     *     title: ?string,
     *     meta_description: ?string,
     *     h1: ?string,
     *     json_ld_types: list<string>,
     *     noindex: bool,
     *     text_length: int,
     * }
     */
    private function emptyResult(): array
    {
        return [
            'canonical' => null,
            'hreflang' => [],
            'title' => null,
            'meta_description' => null,
            'h1' => null,
            'json_ld_types' => [],
            'noindex' => false,
            'text_length' => 0,
        ];
    }

    private function canonical(DOMXPath $xpath): ?string
    {
        $node = $xpath->query(
            "//link[translate(@rel,'ABCDEFGHIJKLMNOPQRSTUVWXYZ','abcdefghijklmnopqrstuvwxyz')='canonical']"
        )?->item(0);

        if (! $node instanceof DOMElement || ! $node->hasAttribute('href')) {
            return null;
        }

        $href = trim($node->getAttribute('href'));

        return $href === '' ? null : $href;
    }

    /**
     * @return array<string, string> locale (as written on the page) => absolute URL
     */
    private function hreflang(DOMXPath $xpath): array
    {
        $result = [];
        $nodes = $xpath->query(
            "//link[translate(@rel,'ABCDEFGHIJKLMNOPQRSTUVWXYZ','abcdefghijklmnopqrstuvwxyz')='alternate' and @hreflang]"
        );

        foreach ($nodes ?? [] as $node) {
            if (! $node instanceof DOMElement) {
                continue;
            }
            $locale = trim($node->getAttribute('hreflang'));
            $href = trim($node->getAttribute('href'));
            if ($locale === '' || $href === '') {
                continue;
            }
            $result[$locale] = $href;
        }

        return $result;
    }

    private function title(DOMDocument $document): ?string
    {
        $node = $document->getElementsByTagName('title')->item(0);

        if (! $node instanceof DOMElement) {
            return null;
        }

        return $this->normalizeWhitespace($node->textContent);
    }

    private function metaContent(DOMXPath $xpath, string $name): ?string
    {
        $node = $xpath->query(sprintf(
            "//meta[translate(@name,'ABCDEFGHIJKLMNOPQRSTUVWXYZ','abcdefghijklmnopqrstuvwxyz')='%s']",
            $name
        ))?->item(0);

        if (! $node instanceof DOMElement || ! $node->hasAttribute('content')) {
            return null;
        }

        $content = trim($node->getAttribute('content'));

        return $content === '' ? null : $content;
    }

    private function h1(DOMDocument $document): ?string
    {
        $node = $document->getElementsByTagName('h1')->item(0);

        if (! $node instanceof DOMElement) {
            return null;
        }

        $text = $this->normalizeWhitespace($node->textContent);

        return $text === '' ? null : $text;
    }

    /**
     * @return list<string>
     */
    private function jsonLdTypes(DOMDocument $document): array
    {
        $types = [];

        foreach ($document->getElementsByTagName('script') as $script) {
            if (! $script instanceof DOMElement) {
                continue;
            }
            if (strtolower(trim($script->getAttribute('type'))) !== 'application/ld+json') {
                continue;
            }
            $decoded = json_decode($script->textContent, true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                continue;
            }
            $this->collectJsonLdTypes($decoded, $types);
        }

        $types = array_values(array_unique($types));
        sort($types, SORT_STRING);

        return $types;
    }

    /**
     * @param  list<string>  $types
     */
    private function collectJsonLdTypes(mixed $node, array &$types): void
    {
        if (! is_array($node)) {
            return;
        }

        if (array_is_list($node)) {
            foreach ($node as $item) {
                $this->collectJsonLdTypes($item, $types);
            }

            return;
        }

        foreach ($node as $key => $value) {
            if ($key === '@type') {
                foreach ((array) $value as $type) {
                    if (is_string($type) && $type !== '') {
                        $types[] = $type;
                    }
                }

                continue;
            }
            $this->collectJsonLdTypes($value, $types);
        }
    }

    private function isNoindex(DOMXPath $xpath): bool
    {
        $content = $this->metaContent($xpath, 'robots');

        if ($content === null) {
            return false;
        }

        return str_contains(strtolower($content), 'noindex');
    }

    private function textLength(DOMDocument $document): int
    {
        $body = $document->getElementsByTagName('body')->item(0);
        $scope = $body ?? $document->documentElement;

        if ($scope === null) {
            return 0;
        }

        foreach (['script', 'style', 'noscript', 'template'] as $tag) {
            $nodes = [];
            foreach ($scope->getElementsByTagName($tag) as $node) {
                $nodes[] = $node;
            }
            foreach ($nodes as $node) {
                $node->parentNode?->removeChild($node);
            }
        }

        $text = $this->normalizeWhitespace($scope->textContent);

        return mb_strlen($text);
    }

    private function normalizeWhitespace(string $text): string
    {
        return trim(preg_replace('/\s+/u', ' ', $text) ?? '');
    }
}
