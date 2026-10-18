<?php

namespace App\Modules\Delivery\Filament\Pages;

use App\Access\PowerLayout;
use App\Modules\Delivery\Models\NovaPoshtaBranch;
use App\Modules\Delivery\Models\NovaPoshtaCity;
use App\Modules\Delivery\NovaPoshta\Directory;
use App\Modules\Rental\ShopTime;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;

/**
 * P-354: the state of the Nova Poshta directory, where the owner already is. Read-only, and it reads the very
 * tables and the very rule the command's `--status` reads ({@see Directory}); there is no second source of truth.
 * No channel is involved: a stale directory does not stop a sale (the checkout asks for plain text), so it is
 * shown, not shouted. Home: Setup (the owner's decision, P-354), beside the other settings screens - the main menu is kept
 * short on purpose (SetupMenuGroupTest), so it lives in the group "Наладка", not among the daily work.
 */
class NovaPoshtaDirectoryScreen extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTruck;

    protected static ?string $navigationLabel = 'Довідник Нової пошти';

    protected static ?string $title = 'Довідник Нової пошти';

    protected static ?string $slug = 'nova-poshta-directory';

    protected static string|\UnitEnum|null $navigationGroup = 'Наладка';

    protected static ?int $navigationSort = 902;

    protected string $view = 'filament.delivery.nova-poshta-directory';

    public static function canAccess(): bool
    {
        return PowerLayout::opens(auth()->user(), self::class);
    }

    /**
     * @return array{state: string, cities: int, branches: int, loaded: ?string, age_days: ?int, fresh_days: int, stale_cities: int, stale_since: ?string}
     */
    public function summary(): array
    {
        $directory = app(Directory::class);
        $loadedAt = $directory->lastLoad()?->finished_at;
        // P-358: the cities the last load could not refresh keep their rows under an older load. The owner sees how many and since when.
        $stale = $directory->staleCities();

        return [
            'state' => $directory->state(),
            'cities' => NovaPoshtaCity::query()->count(),
            'branches' => NovaPoshtaBranch::query()->count(),
            'loaded' => $loadedAt ? ShopTime::format($loadedAt) : null,
            'age_days' => $loadedAt ? (int) $loadedAt->diffInDays(now(), true) : null,
            'fresh_days' => $directory->freshDays(),
            'stale_cities' => $stale['count'],
            'stale_since' => $stale['since'] ? ShopTime::format($stale['since']) : null,
        ];
    }
}
