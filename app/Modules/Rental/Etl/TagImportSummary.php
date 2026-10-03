<?php

namespace App\Modules\Rental\Etl;

/**
 * Counters printed by `rental:catalogue:tags:import` — P-92.
 */
class TagImportSummary
{
    public int $tags = 0;

    public int $translationsRu = 0;

    public int $translationsUk = 0;

    public int $productLinks = 0;

    /** Links whose product is not in `catalogue_products` (the product import has not run, or dropped it). */
    public int $linksSkippedNoProduct = 0;

    /** Tags and links deleted because legacy no longer has them. */
    public int $tagsPruned = 0;

    public int $linksPruned = 0;
}
