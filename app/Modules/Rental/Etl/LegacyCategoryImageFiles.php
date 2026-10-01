<?php

namespace App\Modules\Rental\Etl;

/**
 * Where a category picture lives in the legacy `wa-data` mirror and which of
 * the two copies is the source — P-51, docs/tasks/P-51-category-image.md.
 *
 * Layout (measured 2026-10-01): `<root>/{protected,public}/shop/wmimageincatPlugin/categories/<category_id>/image_<row_id>.<ext>`.
 * `protected` holds the original, `public` a 200 px copy the plugin made.
 * The path is a formula here, not a directory walk like the product locators:
 * the plugin names its files by row id and category id and nothing else.
 *
 * The original always wins; the public copy is the source only when there is
 * no usable original (the same E-08 rule, `source = derivative`). Width,
 * height and size are measured from the chosen file, never taken from the
 * legacy row: the row's `size` does not match the file, and its dimensions
 * are the original's, which a copy does not have.
 */
class LegacyCategoryImageFiles
{
    public function __construct(private readonly string $root) {}

    /**
     * @return array{source: string, path: string, width: int, height: int, size: int, ext: string}|array{source: null, reason: string}
     */
    public function resolve(object $row): array
    {
        $reasons = [];

        foreach (['original' => 'protected', 'derivative' => 'public'] as $source => $tree) {
            $path = $this->path($tree, (int) $row->category_id, (int) $row->id, (string) $row->ext);

            if (! is_file($path)) {
                $reasons[] = "{$tree}: файла немає";

                continue;
            }

            $measured = @getimagesize($path);
            if ($measured === false) {
                $reasons[] = "{$tree}: файл не читається як зображення";

                continue;
            }

            return [
                'source' => $source,
                'path' => $path,
                'width' => (int) $measured[0],
                'height' => (int) $measured[1],
                'size' => (int) filesize($path),
                'ext' => strtolower((string) pathinfo($path, PATHINFO_EXTENSION)),
            ];
        }

        return ['source' => null, 'reason' => implode('; ', $reasons)];
    }

    public function path(string $tree, int $categoryId, int $rowId, string $ext): string
    {
        return rtrim($this->root, '/')."/{$tree}/shop/wmimageincatPlugin/categories/{$categoryId}/image_{$rowId}.{$ext}";
    }
}
