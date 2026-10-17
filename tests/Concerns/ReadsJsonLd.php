<?php

namespace Tests\Concerns;

/**
 * P-315: structured data read the way a machine reads it - each `<script type="application/ld+json">`
 * parsed as JSON, never matched by text (a `grep` for `"@type"` lies: types sit in arrays and nest).
 */
trait ReadsJsonLd
{
    /**
     * @return list<array<string, mixed>> every block of the page; a block that is not valid JSON throws
     */
    protected function jsonLdBlocks(string $html): array
    {
        preg_match_all('~<script type="application/ld\+json">(.*?)</script>~s', $html, $matches);

        return array_map(static fn (string $json) => json_decode($json, true, 512, JSON_THROW_ON_ERROR), $matches[1]);
    }

    /**
     * @param  list<array<string, mixed>>  $blocks
     * @return list<string> every `@type` anywhere in the blocks, once, sorted
     */
    protected function jsonLdTypes(array $blocks): array
    {
        $types = [];
        $walk = function (mixed $node) use (&$walk, &$types): void {
            if (! is_array($node)) {
                return;
            }
            foreach ($node as $key => $value) {
                if ($key === '@type') {
                    foreach ((array) $value as $type) {
                        $types[$type] = true;
                    }
                } else {
                    $walk($value);
                }
            }
        };
        $walk($blocks);
        $types = array_keys($types);
        sort($types, SORT_STRING);

        return $types;
    }

    /**
     * @param  list<array<string, mixed>>  $blocks
     * @return list<string> every key used anywhere in the blocks, once
     */
    protected function jsonLdKeys(array $blocks): array
    {
        $keys = [];
        $walk = function (mixed $node) use (&$walk, &$keys): void {
            if (! is_array($node)) {
                return;
            }
            foreach ($node as $key => $value) {
                if (is_string($key)) {
                    $keys[$key] = true;
                }
                $walk($value);
            }
        };
        $walk($blocks);

        return array_keys($keys);
    }

    /**
     * @param  list<array<string, mixed>>  $blocks
     * @return list<array<string, mixed>> every object of the given type, wherever it sits
     */
    protected function jsonLdObjects(array $blocks, string $type): array
    {
        $found = [];
        $walk = function (mixed $node) use (&$walk, &$found, $type): void {
            if (! is_array($node)) {
                return;
            }
            if (isset($node['@type']) && in_array($type, (array) $node['@type'], true)) {
                $found[] = $node;
            }
            foreach ($node as $value) {
                $walk($value);
            }
        };
        $walk($blocks);

        return $found;
    }
}
