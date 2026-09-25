<?php

namespace App\Modules\Rental\Etl;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

/**
 * `rental:catalogue:images:import` — docs/tasks/E-08-images-from-derivatives.md.
 *
 * `LegacyImageFileLocator` answers "does `shop_product_images.id` have a
 * surviving original in `wa-data/protected`?" This class answers the
 * fallback question E-08 adds: "does it have a legacy-generated *copy* in
 * `wa-data/public` instead?" One image can have many copies (17–21
 * measured 2026-09-25, one per configured thumbnail size), so this returns
 * every candidate file per id rather than picking one — picking the widest
 * jpg/webp among them is `LegacyDerivativeSelector`'s job, not this class's,
 * because it needs to decode each file's actual pixel width (`getimagesize`)
 * to do that correctly, and this class stays a pure filesystem walk like its
 * sibling.
 *
 * Scoped to files directly under a directory whose name is purely numeric
 * (the `shop_product_images.id`) and whose parent is literally named
 * `images` — confirmed empirically against the mirror 2026-09-25:
 * `wa-data/public/shop/products/<a>/<b>/<product>/images/<image_id>/` holds
 * only files, no further subdirectories, while the sibling `video/`
 * directory at the same depth holds unrelated per-product video thumbnails
 * that are not namespaced by image id at all and must not be picked up
 * here.
 */
class LegacyImageDerivativeLocator
{
    public function __construct(private readonly string $root) {}

    /**
     * @return array<int, list<string>> shop_product_images.id => absolute paths of every candidate copy found
     */
    public function locate(): array
    {
        if (! is_dir($this->root)) {
            throw new RuntimeException("LegacyImageDerivativeLocator: root path does not exist or is not a directory: {$this->root}");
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

            $parentDir = $fileInfo->getPath();
            $imageIdCandidate = basename($parentDir);

            // Parent directory name must be purely numeric — the image id —
            // and its own parent must be literally "images" (see class
            // docblock for why: the sibling "video" directory is not
            // namespaced by image id and must not collide here).
            if (! ctype_digit($imageIdCandidate)) {
                continue;
            }

            if (basename(dirname($parentDir)) !== 'images') {
                continue;
            }

            $map[(int) $imageIdCandidate][] = $fileInfo->getPathname();
        }

        return $map;
    }
}
