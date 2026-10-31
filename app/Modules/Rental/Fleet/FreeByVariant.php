<?php

namespace App\Modules\Rental\Fleet;

use App\Modules\Orders\Enums\OrderItemKind;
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
 *  - {@see self::chosen()} - the variant the visitor picked and what the pick MEANS, read off the line's ROLE
 *    ({@see OrderItemVariantRole}, P-542), never off the variant's `condition`. P-573 widened this from the wish
 *    alone to both roles: {@see self::wishLabel()} is now the narrowing that answers «was it a wish», for the
 *    screens that ask only that;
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

    /**
     * P-573: the variant chosen on a RENTAL line, with the role that says what the choice means - the one reader of
     * that fact for both screens. Until this card only a `Wish` was shown, so the ordinary case - a line naming a
     * used piece, role `Piece` - showed the manager nothing at all, though the visitor had chosen a colour or a size.
     *
     * A SALE line answers null on purpose: there the variant IS the thing sold, and the row already names it; a
     * second sentence under it would say the same thing twice. A line with no role (no variant was ever chosen on
     * it) and a line whose variant has no label in any language ({@see FleetUnitResource::labelsFor()}) answer null
     * as well - nothing is invented here.
     *
     * @return array{role: OrderItemVariantRole, label: string}|null
     */
    public function chosen(OrderItem $item): ?array
    {
        if ($item->kind !== OrderItemKind::Rental || $item->variant_role === null || $item->catalogue_product_variant_id === null) {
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
        $label = FleetUnitResource::labelsFor($set)[$variant->id] ?? null;

        return $label === null ? null : ['role' => $item->variant_role, 'label' => $label];
    }

    /**
     * The narrowing of {@see self::chosen()} to the wish alone - for a reader that asks «did the visitor WISH for
     * something», not «what did he choose». Null for a migrated line, a sale and a chosen used piece.
     */
    public function wishLabel(OrderItem $item): ?string
    {
        $chosen = $this->chosen($item);

        return $chosen !== null && $chosen['role'] === OrderItemVariantRole::Wish ? $chosen['label'] : null;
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
