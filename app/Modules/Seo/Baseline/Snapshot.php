<?php

namespace App\Modules\Seo\Baseline;

/**
 * The full document `seo:baseline` writes to docs/seo/<host>-<date>.json and
 * `seo:baseline:compare` reads back.
 */
final class Snapshot
{
    /**
     * @param  list<PageSnapshot>  $pages
     */
    public function __construct(
        public readonly string $sourceUrl,
        public readonly string $capturedAt,
        public readonly ?string $robotsTxtHash,
        public readonly array $pages,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $pages = array_map(static fn (PageSnapshot $page) => $page->toArray(), $this->pages);
        usort($pages, static fn (array $a, array $b) => $a['url'] <=> $b['url']);

        return [
            'captured_at' => $this->capturedAt,
            'pages' => $pages,
            'robots_txt_hash' => $this->robotsTxtHash,
            'source_url' => $this->sourceUrl,
        ];
    }

    public function toJson(): string
    {
        $json = json_encode(
            $this->toArray(),
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );

        return $json === false ? '{}' : $json."\n";
    }

    /**
     * @return array<string, PageSnapshot> keyed by URL
     */
    public function pagesByUrl(): array
    {
        $result = [];
        foreach ($this->pages as $page) {
            $result[$page->url] = $page;
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $pages = array_map(
            static fn (array $page) => PageSnapshot::fromArray($page),
            $data['pages'] ?? []
        );

        return new self(
            sourceUrl: (string) ($data['source_url'] ?? ''),
            capturedAt: (string) ($data['captured_at'] ?? ''),
            robotsTxtHash: $data['robots_txt_hash'] ?? null,
            pages: $pages,
        );
    }

    public static function fromJson(string $json): self
    {
        /** @var array<string, mixed> $data */
        $data = json_decode($json, true, flags: JSON_THROW_ON_ERROR);

        return self::fromArray($data);
    }
}
