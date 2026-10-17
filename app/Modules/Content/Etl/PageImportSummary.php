<?php

namespace App\Modules\Content\Etl;

/**
 * Counters printed by `content:pages:import` — P-308.
 */
class PageImportSummary
{
    public int $pages = 0;

    public int $pagesCreated = 0;

    public int $pagesUpdated = 0;

    public int $pagesUnchanged = 0;

    public int $translations = 0;

    public int $translationsCreated = 0;

    public int $translationsUpdated = 0;

    public int $translationsUnchanged = 0;

    /** Pages with both a Russian and a Ukrainian row. */
    public int $paired = 0;

    /** Pages with one language only. */
    public int $single = 0;

    /** Pages and translations deleted because legacy no longer has the row. */
    public int $pruned = 0;

    /** @var list<int> Legacy ids present in the source and named in PageImporter::SKIPPED. */
    public array $skipped = [];
}
