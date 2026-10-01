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

    /*
    |--------------------------------------------------------------------
    | Legacy product image derivative files (E-08)
    |--------------------------------------------------------------------
    |
    | docs/tasks/E-08-images-from-derivatives.md: for the 514 rows whose
    | original is gone from wa-data/protected, the largest surviving
    | legacy-generated copy under wa-data/public/.../images/<id>/ becomes
    | the source instead. Same read-only mount as images_path, different
    | subtree — configurable for the same reason (fixture directory in
    | tests, never the real mount).
    |
    */

    'images_public_path' => env('LEGACY_IMAGES_PUBLIC_PATH', '/legacy/prokat/wa-data/public/shop/products'),

    /*
    |--------------------------------------------------------------------
    | Legacy wa-data root (P-51)
    |--------------------------------------------------------------------
    |
    | The category pictures of the wmimageincat plugin live under
    | <root>/{protected,public}/shop/wmimageincatPlugin/categories/. Same
    | read-only mount as the product images; tests point it at a fixture
    | directory.
    |
    */

    'wa_data_path' => env('LEGACY_WA_DATA_PATH', '/legacy/prokat/wa-data'),

];
