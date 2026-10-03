<?php

namespace App\Modules\Rental\Etl;

/**
 * Result of `rental:catalogue:category-fields:import` — counts and ids only.
 */
class CategoryFieldsImportSummary
{
    public int $categoriesUpdated = 0;

    public int $includesSubcategoryProducts = 0;

    public int $showOnHomepage = 0;

    public int $keywordsRu = 0;

    public int $keywordsUk = 0;

    public int $categoriesWithFilters = 0;

    public int $filterLinks = 0;

    public int $filterLinksPruned = 0;

    /** @var list<int> legacy category ids not in `catalogue_categories` (run rental:catalogue:import first) */
    public array $skippedNoCategory = [];

    /** @var list<string> "legacy category id:locale" whose translation row does not exist, so the keywords had nowhere to go */
    public array $skippedNoTranslation = [];

    /** @var list<string> "legacy category id:token" filter tokens with no characteristic behind them (run rental:catalogue:features:import first) */
    public array $unresolvedFilterTokens = [];
}
