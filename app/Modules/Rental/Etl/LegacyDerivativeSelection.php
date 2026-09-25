<?php

namespace App\Modules\Rental\Etl;

/**
 * The one candidate `LegacyDerivativeSelector::pickWidest()` picked —
 * E-08, docs/tasks/E-08-images-from-derivatives.md. `width`/`height` are
 * measured from the actual file (`getimagesize`), never from the legacy
 * database row: the card is explicit that the legacy row's width/height
 * describe the vanished *original*, and would lie about a copy.
 */
final class LegacyDerivativeSelection
{
    public function __construct(
        public readonly string $path,
        public readonly int $width,
        public readonly int $height,
        public readonly string $ext,
        public readonly int $size,
    ) {}
}
