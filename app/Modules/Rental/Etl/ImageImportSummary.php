<?php

namespace App\Modules\Rental\Etl;

/**
 * Plain result object for `rental:catalogue:images:import` — counts and
 * `legacy_id`s only, no personal data (CLAUDE.md, same rule as
 * `VariantImportSummary`).
 */
class ImageImportSummary
{
    public int $imagesImported = 0;

    /**
     * Legacy rows whose file could not be found on disk — never turned into
     * a `catalogue_images` row (E-07: "рядок, що вказує в нікуди, гірший за
     * відсутній рядок").
     */
    public int $imagesSkippedNoFile = 0;

    /** @var list<int> shop_product_images.id, for `imagesSkippedNoFile` */
    public array $skippedNoFileLegacyIds = [];

    public int $filesCopied = 0;

    public int $filesAlreadyPresent = 0;

    public int $derivativesGenerated = 0;

    public int $imagesWithDerivativesAlreadyPresent = 0;

    public int $variantLinksImported = 0;

    /**
     * `shop_product_skus.image_id` links whose target image row has no file
     * on disk, so there is no `catalogue_images` row to point the pivot at.
     */
    public int $variantLinksSkippedNoImage = 0;

    /** @var list<int> shop_product_skus.id, for `variantLinksSkippedNoImage` */
    public array $skippedVariantLinkSkuIds = [];
}
