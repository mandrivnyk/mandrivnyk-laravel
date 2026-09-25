<?php

namespace App\Modules\Rental\Etl;

/**
 * `rental:catalogue:images:import` — docs/tasks/E-08-images-from-derivatives.md:
 * "порівнюй за шириною, а не за розміром файлу ... беремо jpg або webp —
 * що ширше; якщо ширини рівні, jpg, бо він джерело для решти."
 *
 * Deliberately restricted to `jpg`/`jpeg` and `webp` — the card's own
 * wording, not "every image format the legacy copies happen to contain".
 * Measured against the real mirror 2026-09-25: 9 of the 514 rows missing
 * an original have **only** GIF copies (legacy's own `ext` for those rows
 * is `gif` too — the original itself was a GIF, e.g. a sizing diagram), so
 * this returns `null` for them and `ImageImporter` skips the row exactly
 * as it already does for a row with no locatable file at all. Every one of
 * those 9 rows' products already has at least one other, renderable photo
 * — see the port report.
 *
 * Width is read from the file itself via `getimagesize()`, never trusted
 * from a filename: the card's own example (`prokat-palatka-alfa2`, product
 * 356) has six differently-named copies — `.970.jpg`, `.750x0.jpg`,
 * `.0x320.jpg`, `.400@2x.jpg`, `.500@2x.jpg`, `.430@2x.jpg` — that all
 * decode to the exact same 532×313 pixels, because the true original was
 * already narrower than every one of those resize targets, so legacy never
 * upscaled it. A filename-based guess would have picked whichever name
 * sorts as "biggest" and been wrong about the true pixel width.
 */
class LegacyDerivativeSelector
{
    private const ACCEPTED_EXTENSIONS = ['jpg', 'jpeg', 'webp'];

    /**
     * @param  list<string>  $paths  every candidate file for one legacy image id (`LegacyImageDerivativeLocator::locate()`'s per-id list)
     */
    public function pickWidest(array $paths): ?LegacyDerivativeSelection
    {
        $candidates = [];

        foreach ($paths as $path) {
            $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
            if (! in_array($ext, self::ACCEPTED_EXTENSIONS, true)) {
                continue;
            }

            $size = @getimagesize($path);
            if ($size === false) {
                continue;
            }

            $candidates[] = [
                'path' => $path,
                'width' => (int) $size[0],
                'height' => (int) $size[1],
                // jpeg normalised to jpg — same extension legacy's own `ext`
                // column uses for the format, and what ImageDerivativeService
                // names its own jpeg derivatives with.
                'ext' => $ext === 'jpeg' ? 'jpg' : $ext,
            ];
        }

        if ($candidates === []) {
            return null;
        }

        $maxWidth = max(array_column($candidates, 'width'));
        $atMaxWidth = array_values(array_filter($candidates, fn (array $c) => $c['width'] === $maxWidth));

        $jpgAtMaxWidth = array_values(array_filter($atMaxWidth, fn (array $c) => $c['ext'] === 'jpg'));
        $pool = $jpgAtMaxWidth !== [] ? $jpgAtMaxWidth : $atMaxWidth;

        // Multiple files can tie on both width and format (the
        // `prokat-palatka-alfa2` case above: six identical-content jpgs at
        // 532px). Sorting by path keeps the pick deterministic across runs
        // — required for idempotency, since the picked path becomes part of
        // `catalogue_images.path`.
        usort($pool, fn (array $a, array $b) => $a['path'] <=> $b['path']);

        $chosen = $pool[0];

        return new LegacyDerivativeSelection(
            path: $chosen['path'],
            width: $chosen['width'],
            height: $chosen['height'],
            ext: $chosen['ext'],
            size: (int) filesize($chosen['path']),
        );
    }
}
