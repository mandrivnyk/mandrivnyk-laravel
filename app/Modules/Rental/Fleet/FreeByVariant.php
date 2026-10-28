<?php

namespace App\Modules\Rental\Fleet;

use App\Modules\Orders\Enums\OrderItemVariantRole;
use App\Modules\Orders\Models\OrderItem;
use App\Modules\Rental\Filament\Resources\FleetUnits\FleetUnitResource;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\FleetUnit;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * P-543: what the manager reads before the phone call (owner, 2026-10-28: the visitor's colour is a WISH, the
 * manager confirms it or steers him to another one). Two facts, nothing more:
 *
 *  - {@see self::wishLabel()} - the variant the visitor picked, read off the line's ROLE
 *    ({@see OrderItemVariantRole::Wish}, P-542), never off the variant's `condition`;
 *  - {@see self::left()} - the units of the product that are free for the dates
 *    ({@see UnitAvailability::freeFor()}, the one counter there is), counted by the variant each names.
 *
 * It only looks: nothing is reserved and nothing is suggested (ADR 0010). A booking holds the PRODUCT, so a
 * free unit of another colour is still a free unit; availability is not counted per variant. Units that name no
 * variant (none do yet, P-538) are not dropped: they stand as one row with `label` null, which the readers
 * word as "variant not named". Labels are the storefront's own, told apart by
 * {@see FleetUnitResource::labelsFor()}; this class composes none.
 */
final class FreeByVariant
{
    public const NOT_NAMED = 'варіант не названо';

    public function __construct(private readonly UnitAvailability $availability) {}

    /** The visitor's wish on the line, or null when the line is not a wish (a migrated line, a sale, a used piece). */
    public function wishLabel(OrderItem $item): ?string
    {
        if ($item->variant_role !== OrderItemVariantRole::Wish || $item->catalogue_product_variant_id === null) {
            return null;
        }

        $variant = $item->variant;
        if ($variant === null) {
            return null;
        }

        // Told apart among the product's rows of the SAME condition only: a new and a used row that read alike
        // are the same colour, which is exactly what the manager compares.
        $set = $this->sameConditionRows((int) $variant->catalogue_product_id, $variant->condition->value);
        if (! $set->contains('id', $variant->id)) {
            $set->push($variant->loadMissing('translations'));
        }

        return FleetUnitResource::labelsFor($set)[$variant->id] ?? null;
    }

    /**
     * The product's rows of one condition, asked once per (product, condition) for the request: an order card
     * calls this for EVERY wish line, and the biggest order on dev holds 13 rental lines (measured 2026-10-28).
     * What is left per line - `freeFor()` and the labels of the units it returns - is intrinsic: every line has
     * its own dates. `once()` is flushed between tests.
     *
     * @return Collection<int, CatalogueProductVariant>
     */
    private function sameConditionRows(int $productId, string $condition): Collection
    {
        return once(fn () => CatalogueProductVariant::query()->with('translations')
            ->where('catalogue_product_id', $productId)
            ->where('condition', $condition)
            ->orderBy('sort')->orderBy('id')->get())->collect();
    }

    /**
     * @return list<array{label: ?string, count: int}> named variants by label, then the unnamed ones last
     */
    public function left(int $productId, CarbonInterface $from, CarbonInterface $to, ?int $locationId = null): array
    {
        $free = $this->availability->freeFor($productId, $from, $to, $locationId);
        if ($free->isEmpty()) {
            return [];
        }

        $variants = CatalogueProductVariant::query()->with('translations')
            ->whereIn('id', $free->pluck('catalogue_product_variant_id')->filter()->unique()->all())
            ->get();
        $labels = FleetUnitResource::labelsFor($variants);

        $rows = [];
        $unnamed = 0;
        foreach ($free as $unit) {
            /** @var FleetUnit $unit */
            $label = $unit->catalogue_product_variant_id === null ? null : ($labels[$unit->catalogue_product_variant_id] ?? null);
            if ($label === null) {
                $unnamed++;

                continue;
            }
            $rows[$label] = ($rows[$label] ?? 0) + 1;
        }
        ksort($rows);

        $out = [];
        foreach ($rows as $label => $count) {
            $out[] = ['label' => (string) $label, 'count' => $count];
        }
        if ($unnamed > 0) {
            $out[] = ['label' => null, 'count' => $unnamed];
        }

        return $out;
    }

    /** The sentence both screens print. Empty list is said, not left blank. */
    public static function sentence(array $left): string
    {
        if ($left === []) {
            return 'Вільних одиниць на ці дати немає.';
        }

        return 'Вільні на ці дати: '.implode(', ', array_map(
            fn (array $r): string => ($r['label'] ?? self::NOT_NAMED).' — '.$r['count'],
            $left,
        )).'.';
    }
}
