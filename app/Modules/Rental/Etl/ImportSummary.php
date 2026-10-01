<?php

namespace App\Modules\Rental\Etl;

/**
 * Plain result object for `rental:catalogue:import` — counts only, no
 * customer data ever passes through this ETL to begin with (CLAUDE.md: the
 * legacy databases hold personal data, reports carry aggregates only).
 */
class ImportSummary
{
    public int $categoriesImported = 0;

    public int $categoryTranslationsRu = 0;

    public int $categoryTranslationsUk = 0;

    public int $productsImported = 0;

    public int $productTranslationsRu = 0;

    public int $productTranslationsUk = 0;

    public int $tariffsImported = 0;

    public int $tariffTiersImported = 0;

    public int $tariffsRemoved = 0;

    public int $categoryLinksImported = 0;

    public int $categoriesRemoved = 0;
}
