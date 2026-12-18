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
use Illuminate\Contracts\Support\Htmlable;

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

    public static function getNavigationLabel(): string|Htmlable
    {
        return __('Довідник Нової пошти');
    }

    public function getTitle(): string|Htmlable
    {
        return __('Довідник Нової пошти');
    }

    protected static ?string $slug = 'nova-poshta-directory';

    public static function getNavigationGroup(): string|\UnitEnum|null
    {
        return __('Наладка');
    }

    protected static ?int $navigationSort = 902;

    protected string $view = 'filament.delivery.nova-poshta-directory';

    public static function canAccess(): bool
    {
        return PowerLayout::opens(auth()->user(), self::class);
    }

    /** P-367: how many missed page numbers the screen names; the rest are said as a count, never dropped silently. */
    public const PAGES_SHOWN = 40;

    /** The reasons of a skipped page, in words; one that is not here is shown by its own code. */
    public static function reasonLabel(string $code): string
    {
        return match (true) {
            $code === 'timeout' => __('не відповіла вчасно (таймаут)'),
            $code === 'connection' => __('зʼєднання не відкрилось'),
            $code === 'http_429' => __('служба обмежила частоту запитів (код 429)'),
            $code === 'refused' => __('служба відповіла відмовою'),
            $code === 'not_a_list' => __('відповідь без списку відділень'),
            str_starts_with($code, 'http_') => __('код відповіді').' '.substr($code, 5),
            default => $code,
        };
    }

    /**
     * @return array{state: string, cities: int, branches: int, loaded: ?string, age_days: ?int, fresh_days: int, stale_cities: int, stale_since: ?string, full_loaded: ?string, pages_failed: int, pages_text: string, pages_not_shown: int, why: list<array{reason: string, pages: int}>}
     */
    public function summary(): array
    {
        $directory = app(Directory::class);
        $loadedAt = $directory->lastLoad()?->finished_at;
        // P-358: the cities the last load could not refresh keep their rows under an older load. The owner sees how many and since when.
        $stale = $directory->staleCities();
        // P-367: the date of the last load that answered every page, apart from the last one; and what the last one missed.
        $fullAt = $directory->lastFullLoad()?->finished_at;
        $missed = $directory->missedPages();
        $shown = array_slice($missed['numbers'], 0, self::PAGES_SHOWN);

        return [
            'state' => $directory->state(),
            'cities' => NovaPoshtaCity::query()->count(),
            'branches' => NovaPoshtaBranch::query()->count(),
            'loaded' => $loadedAt ? ShopTime::format($loadedAt) : null,
            'age_days' => $loadedAt ? (int) $loadedAt->diffInDays(now(), true) : null,
            'fresh_days' => $directory->freshDays(),
            'stale_cities' => $stale['count'],
            'stale_since' => $stale['since'] ? ShopTime::format($stale['since']) : null,
            'full_loaded' => $fullAt ? ShopTime::format($fullAt) : null,
            'pages_failed' => $missed['pages'],
            'pages_text' => implode(', ', $shown),
            'pages_not_shown' => max(0, count($missed['numbers']) - count($shown)),
            'why' => collect($missed['why'])->sortDesc()->map(fn (int $n, string $k): array => ['reason' => self::reasonLabel($k), 'pages' => $n])->values()->all(),
        ];
    }
}
