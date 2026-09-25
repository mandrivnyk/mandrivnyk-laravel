<?php

namespace App\Modules\Rental\Etl;

/**
 * The one candidate `LegacyDerivativeSelector::pickWidest()` picked —
 * E-08, docs/tasks/E-08-images-from-derivatives.md. `width`/`height` are
 * measured from the actual file (`getimagesize`), never from the legacy
 * database row: the card is explicit that the legacy row's width/height
 * describe the vanished *original*, and would lie about a copy.
 *
 * `isAnimatedGif` — E-09, docs/tasks/E-09-images-small-and-gif.md: `true`
 * only when `ext === 'gif'` and the file has more than one frame. Always
 * `false` for every other format. Informational only — the row is still
 * imported and its derivatives still generated from the first frame; see
 * `LegacyDerivativeSelector::isAnimatedGif()`'s docblock for why nothing
 * needs to branch on it beyond reporting the `legacy_id`.
 */
final class LegacyDerivativeSelection
{
    public function __construct(
        public readonly string $path,
        public readonly int $width,
        public readonly int $height,
        public readonly string $ext,
        public readonly int $size,
        public readonly bool $isAnimatedGif = false,
    ) {}
}
