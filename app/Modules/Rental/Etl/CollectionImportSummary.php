<?php

namespace App\Modules\Rental\Etl;

/** Counters printed by `rental:catalogue:collections:import` — P-309. */
class CollectionImportSummary
{
    public int $collections = 0;

    public int $collectionsCreated = 0;

    public int $collectionsUpdated = 0;

    public int $collectionsUnchanged = 0;

    public int $translations = 0;

    public int $entries = 0;

    public int $entriesCreated = 0;

    public int $entriesUpdated = 0;

    public int $entriesUnchanged = 0;

    public int $relations = 0;

    public int $relationsCreated = 0;

    public int $relationsUpdated = 0;

    public int $relationsUnchanged = 0;

    /** Rows deleted because legacy no longer has them. */
    public int $pruned = 0;

    /** shop_set_products rows with an empty set_id: belong to no collection, not imported. */
    public int $noSet = 0;

    /** @var list<string> entries whose product is not in our catalogue: "set:product" */
    public array $entriesSkipped = [];

    /** @var list<string> relations skipped, "product:type:related (reason)" */
    public array $relationsSkipped = [];
}
