<?php

namespace App\Modules\Rental\Etl;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

/**
 * docs/tasks/E-07-product-images-etl.md: "Мапу image_id → шлях будуй одним
 * проходом по теці protected за префіксом імені файлу, не формулою
 * `<a>/<b>`." Confirmed empirically 2026-09-25: the `<a>/<b>` bucket a naive
 * reader would guess from `wa-data/protected/shop/products/00/03/300/...`
 * (`a = id % 100`, `b = floor(id / 100)`) *does* hold for the two rows the
 * card cites, but the mirror mounted into this container has gaps that no
 * formula would predict — some product directories are missing their whole
 * `images/` subfolder, some rows point at filenames absent from an
 * otherwise-populated one (see the ETL port report's "Відкриті питання").
 * A one-pass filesystem walk is the only way to know which `image_id`s
 * actually have a file, which is exactly what this class answers and
 * nothing else — it does not care whether a legacy DB row exists for a
 * given id.
 *
 * Scoped to files directly under a directory literally named `images`,
 * confirmed empirically necessary: `wa-data/protected/shop/products` also
 * holds `<product>/sku_file/<n>.<ext>` (unrelated per-SKU attachments, not
 * product photos) and a stray `<product>/video.jpg`. Legacy image ids and
 * `sku_file` ids are independent auto-increments that collide — id 1522
 * names both `01/02/201/images/1522.IMG_20190201_123731.jpg` (a real
 * product photo) and `32/02/232/sku_file/1522.jpg` (unrelated) — so
 * widening the scan beyond `images/` would silently resolve some ids to the
 * wrong file.
 */
class LegacyImageFileLocator
{
    public function __construct(private readonly string $root) {}

    /**
     * @return array<int, string> shop_product_images.id => absolute path on this filesystem
     */
    public function locate(): array
    {
        if (! is_dir($this->root)) {
            throw new RuntimeException("LegacyImageFileLocator: root path does not exist or is not a directory: {$this->root}");
        }

        $map = [];

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST,
        );

        foreach ($iterator as $fileInfo) {
            /** @var \SplFileInfo $fileInfo */
            if (! $fileInfo->isFile()) {
                continue;
            }

            // Parent directory must be literally named "images" — see the
            // class docblock for why (sku_file id collision).
            if (basename($fileInfo->getPath()) !== 'images') {
                continue;
            }

            if (preg_match('/^(\d+)\./', $fileInfo->getFilename(), $matches) !== 1) {
                continue;
            }

            $map[(int) $matches[1]] = $fileInfo->getPathname();
        }

        return $map;
    }
}
