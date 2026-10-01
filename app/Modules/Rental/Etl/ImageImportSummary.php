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

    /** Of `imagesImported`, how many kept the legacy original file (E-07). */
    public int $imagesImportedFromOriginal = 0;

    /**
     * Of `imagesImported`, how many had no surviving original and were
     * sourced from the widest legacy-generated copy instead — E-08,
     * docs/tasks/E-08-images-from-derivatives.md. `CatalogueImage::source`
     * is `derivative` for these rows.
     */
    public int $imagesImportedFromDerivative = 0;

    /**
     * Legacy rows with no locatable file at all — neither a surviving
     * original nor a usable (jpg/webp) copy — never turned into a
     * `catalogue_images` row (E-07: "рядок, що вказує в нікуди, гірший за
     * відсутній рядок").
     */
    public int $imagesSkippedNoFile = 0;

    /** @var list<int> shop_product_images.id, for `imagesSkippedNoFile` */
    public array $skippedNoFileLegacyIds = [];

    /**
     * Why each `skippedNoFileLegacyIds` entry has no source — E-09,
     * docs/tasks/E-09-images-small-and-gif.md: "рядок ... звітується з
     * legacy_id і причиною," not just counted.
     *
     * @var array<int, string> shop_product_images.id => reason (`LegacyDerivativeSelector::describeRejection()`)
     */
    public array $skippedNoFileReasons = [];

    /**
     * `shop_product_images.id` whose chosen source is a GIF with more than
     * one frame — E-09: "якщо колись трапиться анімований GIF ... legacy_id
     * іде у звіт. Падати через це не треба." The row is still imported from
     * the first frame; this is purely so the fact is visible.
     *
     * @var list<int>
     */
    public array $animatedGifLegacyIds = [];

    /**
     * Legacy rows left alone because a human removed the photo
     * (`catalogue_image_removals`, P-52). Not a failure and not a silent
     * skip: shown on every run with the ids.
     */
    public int $imagesSkippedRemoved = 0;

    /** @var list<int> shop_product_images.id, for `imagesSkippedRemoved` */
    public array $skippedRemovedLegacyIds = [];

    /** Variant links not created because their image was removed by a human. */
    public int $variantLinksSkippedRemoved = 0;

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
