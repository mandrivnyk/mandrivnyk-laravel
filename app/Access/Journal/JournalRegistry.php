<?php

namespace App\Access\Journal;

use App\Modules\Content\Journal\StaticPageEventsSource;
use App\Modules\Customers\Journal\ClientEventsSource;
use App\Modules\Orders\Journal\OrderEventsSource;
use App\Modules\Rental\Journal\BookingEventsSource;
use App\Modules\Rental\Journal\CatalogueEventsSource;
use App\Modules\Rental\Journal\FleetUnitEventsSource;
use App\Modules\Rental\Journal\ShopSettingEventsSource;
use App\Modules\Suppliers\Journal\StockSyncSupplierEventsSource;

/**
 * P-280: the journals the screen reads, in the order of its tabs. This list is the ONLY place a
 * journal is named for the screen: the tabs, the counts, the filters and the rows all come from it.
 * A new journal is one line here, and JournalRegistryTest stops the build when a model of an event
 * with an actor exists and is not in this list.
 */
final class JournalRegistry
{
    /** @var list<JournalSource>|null set by a test, never by the application */
    private static ?array $override = null;

    /** @return list<class-string<JournalSource>> */
    public static function classes(): array
    {
        return [
            OrderEventsSource::class,
            BookingEventsSource::class,
            FleetUnitEventsSource::class,
            ClientEventsSource::class,
            CatalogueEventsSource::class,
            ShopSettingEventsSource::class,
            StockSyncSupplierEventsSource::class,
            StaticPageEventsSource::class,
            AccessEventsSource::class,
        ];
    }

    /** @return list<JournalSource> */
    public static function sources(): array
    {
        return self::$override ?? array_map(fn (string $class): JournalSource => app($class), self::classes());
    }

    public static function find(string $key): ?JournalSource
    {
        foreach (self::sources() as $source) {
            if ($source->key() === $key) {
                return $source;
            }
        }

        return null;
    }

    /** @param  list<JournalSource>|null  $sources  a test's own list; null puts the real one back */
    public static function fake(?array $sources): void
    {
        self::$override = $sources;
    }
}
