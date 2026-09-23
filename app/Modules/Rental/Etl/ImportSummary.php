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

    /** @var array<int, string> legacy shop_product.id => reason */
    public array $productsSkipped = [];

    public int $productTranslationsRu = 0;

    public int $productTranslationsUk = 0;

    public int $tariffsImported = 0;

    public int $tariffTiersImported = 0;

    /**
     * `rental_product_translations.summary` is `string` (varchar(255));
     * legacy `summary` text runs up to 640 characters (53 of 201 ru rows,
     * 46 of the uk rows, measured 2026-09-23). Rows that don't fit are
     * imported with `summary = null` rather than silently truncated —
     * see the E-01 report, "Відкриті питання".
     *
     * @var string[] "{legacy shop_product.id}:{locale}"
     */
    public array $summaryTooLong = [];
}
