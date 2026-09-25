<?php

return [

    /*
    |--------------------------------------------------------------------
    | Legacy product image files (E-07)
    |--------------------------------------------------------------------
    |
    | docs/tasks/E-07-product-images-etl.md: originals live in
    | wa-data/protected, mounted read-only into the `app` container at
    | /legacy/prokat/wa-data (compose.yaml). Configurable so tests can
    | point LegacyImageFileLocator at a fixture directory instead
    | (CLAUDE.md: "Тести не ходять у легасі-базу" — the filesystem
    | equivalent applies to legacy files too).
    |
    */

    'images_path' => env('LEGACY_IMAGES_PATH', '/legacy/prokat/wa-data/protected/shop/products'),

];
