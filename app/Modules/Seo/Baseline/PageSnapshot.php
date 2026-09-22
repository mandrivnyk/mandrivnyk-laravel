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

        return [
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
        );
    }
}
