<?php

namespace App\Modules\Suppliers\Enrichment;

use App\Modules\Suppliers\Models\StockSyncItem;
use Closure;
use Illuminate\Support\Facades\Cache;

/**
 * P-682: a successful answer of an enricher, kept ten minutes per row. A failure is NOT kept - a supplier
 * that was down a minute ago must be asked again. The stored value is plain arrays, not the object, so a
 * cache store that serialises cannot hand back something else.
 */
final class EnrichmentCache
{
    public const MINUTES = 10;

    /** @param  Closure(): EnrichedRow  $make */
    public static function remember(StockSyncItem $item, Closure $make): EnrichedRow
    {
        $key = 'supplier-enrich:'.$item->getKey().':'.md5(trim((string) $item->vendor_code));

        $stored = Cache::get($key);
        // P-687: an entry written before the description existed has no such key, and is asked again.
        if (is_array($stored) && isset($stored['images'], $stored['attributes']) && array_key_exists('description', $stored)) {
            return new EnrichedRow($stored['images'], $stored['attributes'], $stored['description']);
        }

        $row = $make();
        Cache::put($key, ['images' => $row->images, 'attributes' => $row->attributes, 'description' => $row->description], now()->addMinutes(self::MINUTES));

        return $row;
    }
}
