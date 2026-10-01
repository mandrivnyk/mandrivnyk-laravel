<?php

namespace App\Modules\Rental\Etl;

/**
 * Result of `rental:catalogue:category-images:import` — counts and ids only,
 * no personal data.
 */
class CategoryImageImportSummary
{
    public int $imported = 0;

    public int $fromOriginal = 0;

    public int $fromDerivative = 0;

    public int $filesCopied = 0;

    public int $filesAlreadyPresent = 0;

    public int $derivativesGenerated = 0;

    public int $withDerivativesAlreadyPresent = 0;

    /** @var array<int, string> legacy row id => reason, rows with no usable file (not imported) */
    public array $skippedNoFile = [];

    /** @var list<int> legacy row ids whose category is not in `catalogue_categories` yet */
    public array $skippedNoCategory = [];
}
