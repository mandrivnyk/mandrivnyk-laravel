<?php

namespace App\Modules\Rental\Etl;

/**
 * Plain result object for `rental:catalogue:variants:import` — counts
 * only, no personal data (CLAUDE.md, same rule as `ImportSummary`).
 */
class VariantImportSummary
{
    public int $suppliersImported = 0;

    public int $variantsImported = 0;

    public int $variantTranslationsRu = 0;

    public int $variantTranslationsUk = 0;

    public int $ownStockRowsImported = 0;

    public int $supplierStockRowsImported = 0;
}
