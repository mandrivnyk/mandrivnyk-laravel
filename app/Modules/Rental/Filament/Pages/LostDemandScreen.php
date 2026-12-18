<?php

namespace App\Modules\Rental\Filament\Pages;

use App\Access\PowerLayout;
use App\Modules\Rental\Fleet\Sheet\FleetModelMapRows;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\RentalLostDemand;
use App\Modules\Rental\ShopTime;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Throwable;

/**
 * P-194 / ADR 0010 item 5: what the shop lacked, per model, for a period. This is the list of
 * purchases. Reads `rental_lost_demand` and nothing else. Every row is one press of the button on
 * the order form, made by a manager who decided the demand was lost; nothing is folded or settled.
 *
 * Per model: how many presses (`times`), and the largest shortfall the manager SAW in any of them.
 * The largest, not the sum: two requests for the same missing tent may be one missing tent, so the
 * sum would overstate what to buy. The shortfall is a snapshot of the screen at the press, not
 * measured occupancy; it is null (shown as "невідомо") for rows of a model with no entered
 * capacity, and a model whose every row is such still appears with its count. The period selects
 * by the day of the press.
 *
 * P-200: ZERO IS NOT "NOTHING LACKED". The press is the manager's claim that the thing was missing;
 * the numbers are only what the screen showed, and the manager presses precisely where they lie
 * (stale capacity, a broken or lost item). So a model whose largest shown shortfall is null (no
 * capacity) or 0 (the screen showed room) is "not measured" (`measured` = false): the claim stands,
 * the size is unknown. Two quantities are shown: `times` (how many times it was said) and the
 * measured shortfall in units.
 *
 * ORDER, in words: most units lacking first, where a model that was claimed but not measured counts
 * as lacking one unit (the least a claim means) and so never stands below a model with shortfall 1;
 * ties go to the model claimed more times; the rest by id, oldest first.
 *
 * Full-access role like the capacity screen (ADR 0028): the list reveals
 * the size of the fleet.
 */
class LostDemandScreen extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShoppingCart;

    public static function getNavigationLabel(): string|Htmlable
    {
        return __('Чого не вистачало');
    }

    public function getTitle(): string|Htmlable
    {
        return __('Чого не вистачало');
    }

    protected static ?string $slug = 'lost-demand';

    protected static ?int $navigationSort = 60;

    protected string $view = 'filament.rental.fleet.lost-demand';

    public string $from = '';

    public string $to = '';

    public function mount(): void
    {
        $this->to = ShopTime::dateString();
        $this->from = ShopTime::today()->subDays(89)->toDateString();
    }

    public static function canAccess(): bool
    {
        return PowerLayout::opens(auth()->user(), self::class);
    }

    /** @return list<array{id:int,legacy_id:?int,name:string,times:int,shortfall:?int,capacity:?int,measured:bool}> */
    public function rows(): array
    {
        try {
            [$from, $to] = ShopTime::dayBounds($this->from, $this->to);
        } catch (Throwable) {
            return [];
        }

        $sums = RentalLostDemand::query()
            ->whereBetween('created_at', [$from, $to])
            ->groupBy('catalogue_product_id')
            ->selectRaw('catalogue_product_id, count(*) as times, max(shortfall) as shortfall, max(capacity) as capacity')
            ->get();

        $products = CatalogueProduct::query()->with('translations')->whereIn('id', $sums->pluck('catalogue_product_id'))->get()->keyBy('id');

        return $sums->map(fn ($r): array => [
            'id' => (int) $r->catalogue_product_id,
            'legacy_id' => $products[$r->catalogue_product_id]->legacy_id === null ? null : (int) $products[$r->catalogue_product_id]->legacy_id,
            'name' => FleetModelMapRows::name($products[$r->catalogue_product_id]),
            'times' => (int) $r->times,
            'shortfall' => $r->shortfall === null ? null : (int) $r->shortfall,
            'capacity' => $r->capacity === null ? null : (int) $r->capacity,
            'measured' => $r->shortfall !== null && (int) $r->shortfall > 0,
        ])->sort(fn (array $x, array $y): int => [self::weight($y), $y['times'], $x['id']] <=> [self::weight($x), $x['times'], $y['id']])->values()->all();
    }

    /** Units lacking for ordering only: a claim without a measured shortfall counts as one unit. */
    private static function weight(array $row): int
    {
        return $row['measured'] ? (int) $row['shortfall'] : 1;
    }
}
