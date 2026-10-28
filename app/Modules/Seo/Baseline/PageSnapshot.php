<?php

namespace App\Modules\Seo\Baseline;

/**
 * SEO-relevant facts captured for a single URL, per docs/tasks/P-03-seo-baseline.md.
 */
final class PageSnapshot
{
    /**
     * @param  array<string, string>  $hreflang  locale => absolute URL, as printed on the page
     * @param  list<string>  $jsonLdTypes  sorted, de-duplicated `@type` values
     * @param  ?array<string, list<string>>  $og  P-445: `og:*`, `product:*` and `twitter:*` tags, key => values. **null
     *                                            is not `[]`**: null - the snapshot was taken before the field existed
     *                                            (nobody looked); `[]` - somebody looked and the page prints none
     * @param  ?array{h2: list<string>, h3: list<string>}  $headings  P-445: the same, for the `<h2>`/`<h3>` texts in document order
     */
    public function __construct(
        public readonly string $url,
        public readonly int $status,
        public readonly ?string $redirectTo,
        public readonly ?string $canonical,
        public readonly array $hreflang,
        public readonly ?string $title,
        public readonly ?string $metaDescription,
        public readonly ?string $h1,
        public readonly array $jsonLdTypes,
        public readonly bool $noindex,
        public readonly int $textLength,
        public readonly ?array $og = null,
        public readonly ?array $headings = null,
    ) {}

    /**
     * Keys are sorted alphabetically so two snapshots diff cleanly in git.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $hreflang = $this->hreflang;
        ksort($hreflang);

        $jsonLdTypes = $this->jsonLdTypes;
        sort($jsonLdTypes, SORT_STRING);

        $page = [
            'canonical' => $this->canonical,
            'h1' => $this->h1,
            // Cast to object: an empty map must stay `{}` in JSON, not turn into `[]`.
            'hreflang' => (object) $hreflang,
            'json_ld_types' => $jsonLdTypes,
            'meta_description' => $this->metaDescription,
            'noindex' => $this->noindex,
            'redirect_to' => $this->redirectTo,
            'status' => $this->status,
            'text_length' => $this->textLength,
            'title' => $this->title,
            'url' => $this->url,
        ];

        // Written only when taken: a snapshot of before P-445 serialises exactly as it was read.
        if ($this->og !== null) {
            $page['og'] = (object) $this->og;
        }
        if ($this->headings !== null) {
            $page['headings'] = $this->headings;
        }
        ksort($page);

        return $page;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            url: (string) ($data['url'] ?? ''),
            status: (int) ($data['status'] ?? 0),
            redirectTo: $data['redirect_to'] ?? null,
            canonical: $data['canonical'] ?? null,
            hreflang: (array) ($data['hreflang'] ?? []),
            title: $data['title'] ?? null,
            metaDescription: $data['meta_description'] ?? null,
            h1: $data['h1'] ?? null,
            jsonLdTypes: array_values((array) ($data['json_ld_types'] ?? [])),
            noindex: (bool) ($data['noindex'] ?? false),
            textLength: (int) ($data['text_length'] ?? 0),
            og: array_key_exists('og', $data) && $data['og'] !== null ? array_map(fn ($values) => array_values((array) $values), (array) $data['og']) : null,
            headings: array_key_exists('headings', $data) && $data['headings'] !== null ? [
                'h2' => array_values((array) ($data['headings']['h2'] ?? [])),
                'h3' => array_values((array) ($data['headings']['h3'] ?? [])),
            ] : null,
        );
    }
}
