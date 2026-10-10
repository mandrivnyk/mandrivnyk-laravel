<?php

namespace App\Modules\Rental\Filament\Pages;

use App\Modules\Rental\Fleet\Sheet\FleetModelMapRows;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\RentalLostDemand;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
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
 * by the day of the press. Full-access role like the capacity screen (ADR 0028): the list reveals
 * the size of the fleet.
 */
class LostDemandScreen extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShoppingCart;

    protected static ?string $navigationLabel = 'Чого не вистачало';

    protected static ?string $title = 'Чого не вистачало';

    protected static ?string $slug = 'lost-demand';

    protected static ?int $navigationSort = 60;

    protected string $view = 'filament.rental.fleet.lost-demand';

    public string $from = '';

    public string $to = '';

    public function mount(): void
    {
        $this->to = now()->toDateString();
        $this->from = now()->subDays(89)->toDateString();
    }

    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->hasFullAccess();
    }

    /** @return list<array{id:int,legacy_id:?int,name:string,times:int,shortfall:?int,capacity:?int}> */
    public function rows(): array
    {
        try {
            $from = CarbonImmutable::parse($this->from)->startOfDay();
            $to = CarbonImmutable::parse($this->to)->endOfDay();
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
        ])->sort(fn (array $x, array $y): int => [$y['shortfall'] ?? -1, $y['times'], $x['id']] <=> [$x['shortfall'] ?? -1, $x['times'], $y['id']])->values()->all();
    }
}
