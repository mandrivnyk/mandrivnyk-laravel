<?php

namespace App\Modules\Suppliers\Enrichment;

use App\Modules\Suppliers\Models\StockSyncItem;

/**
 * P-682: where the photos and the characteristics of ONE price-list row come from. One implementation
 * per supplier, because every supplier keeps them somewhere else (Tramp: inside its own YML price list;
 * another may need a page or a folder). Photos and characteristics, plus (P-687) the supplier's raw description as a
 * reference only - never as our text, and no translation (ADR 0041).
 *
 * An implementation either returns what it FOUND or throws {@see EnrichmentFailed} with a sentence a
 * person reads; it never guesses. «Nothing found» is a failure too, not an empty answer, so that the
 * caller cannot mistake silence for «this product has no photos».
 */
interface SupplierEnricher
{
    /** @throws EnrichmentFailed */
    public function enrich(StockSyncItem $item): EnrichedRow;
}
