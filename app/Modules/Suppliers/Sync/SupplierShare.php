<?php

namespace App\Modules\Suppliers\Sync;

use App\Modules\Suppliers\Models\StockSyncSupplier;
use App\Modules\Suppliers\Models\Supplier;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * P-526: where the supplier's number goes. In the legacy a profile wrote into ITS OWN warehouse
 * (`stock_id = 2`, «Склад»), and `shop_product_skus.count` was the SUM of the warehouses, so the shop's
 * part («В магазине») was out of the profile's reach by construction. Ours wrote the supplier's number
 * straight into `variants.stock` - the sum - and the shop's part vanished (13 SKUs on the 27.10 legacy
 * measure, two of them holding 10 976 of 11 296 units).
 *
 * The number now lives in `catalogue_variant_supplier_stocks` (variant x supplier), and `variants.stock`
 * is DERIVED from it:
 *
 * ```
 * stock = rest + the sum over the suppliers' rows          rest = max(0, stock - the sum of the rows)
 * ```
 *
 * `rest` is everything the supplier rows do not account for - the shop's own part. It has no table of its
 * own (E-06: our stock is not imported from the legacy and `catalogue_variant_stocks` stays empty until a
 * human keeps it), so it is read as what is left of the stored total, and an application changes ONLY its
 * supplier's row and moves the total by the same amount. A negative rest is clamped at zero: the total
 * was already lower than the rows (an earlier application that wrote the total).
 *
 * The profile and the catalogue's supplier are matched by `code` (the importer took both from the same
 * legacy table); a code with no supplier row is created on APPLY, never on a preview.
 */
class SupplierShare
{
    public static function supplierId(StockSyncSupplier $profile): ?int
    {
        $id = Supplier::where('code', $profile->code)->value('id');

        return $id === null ? null : (int) $id;
    }

    /**
     * What each variant's rows say: the sum over all suppliers and this supplier's own row (null = no row).
     *
     * @param  list<int>  $variantIds
     * @return array<int, array{sum: int, own: ?int}>
     */
    public static function rows(array $variantIds, ?int $supplierId): array
    {
        $out = [];
        if ($variantIds === []) {
            return $out;
        }
        $rows = DB::table('catalogue_variant_supplier_stocks')
            ->whereIn('catalogue_product_variant_id', array_values(array_unique($variantIds)))
            ->get(['catalogue_product_variant_id as variant_id', 'supplier_id', 'quantity']);
        foreach ($rows as $row) {
            $id = (int) $row->variant_id;
            $out[$id] ??= ['sum' => 0, 'own' => null];
            $out[$id]['sum'] += (int) $row->quantity;
            if ($supplierId !== null && (int) $row->supplier_id === $supplierId) {
                $out[$id]['own'] = (int) $row->quantity;
            }
        }

        return $out;
    }

    /** The total after this supplier's row becomes `$quantity`. */
    public static function totalAfter(?int $stock, array $held, int $quantity): int
    {
        $sum = $held['sum'] ?? 0;
        $rest = max(0, ($stock ?? 0) - $sum);

        return $rest + ($sum - ($held['own'] ?? 0)) + max(0, $quantity);
    }

    /** Whether the supplier's row would change (a missing row is only made for a positive number). */
    public static function rowChanges(array $held, int $quantity): bool
    {
        $own = $held['own'] ?? null;

        return $own === null ? $quantity > 0 : $own !== max(0, $quantity);
    }

    /**
     * The change a position of the file makes to one variant: the total's pair and the row's pair.
     *
     * @return array<string, array{from: mixed, to: mixed}>
     */
    public static function change(?int $stock, array $held, int $quantity): array
    {
        $changes = [];
        $to = self::totalAfter($stock, $held, $quantity);
        if ($stock !== $to) {
            $changes['stock'] = ['from' => $stock, 'to' => $to];
        }
        if (self::rowChanges($held, $quantity)) {
            $changes['supplier'] = ['from' => $held['own'] ?? null, 'to' => max(0, $quantity)];
        }

        return $changes;
    }

    /** Writes the supplier's row; a row that does not exist is made only for a number above zero. */
    public static function write(int $variantId, int $supplierId, int $quantity): void
    {
        $quantity = max(0, $quantity);
        $exists = DB::table('catalogue_variant_supplier_stocks')
            ->where('catalogue_product_variant_id', $variantId)->where('supplier_id', $supplierId)->exists();
        if (! $exists && $quantity === 0) {
            return;
        }
        $now = now();
        if ($exists) {
            DB::table('catalogue_variant_supplier_stocks')
                ->where('catalogue_product_variant_id', $variantId)->where('supplier_id', $supplierId)
                ->update(['quantity' => $quantity, 'synced_at' => $now, 'updated_at' => $now]);

            return;
        }
        DB::table('catalogue_variant_supplier_stocks')->insert([
            'catalogue_product_variant_id' => $variantId, 'supplier_id' => $supplierId,
            'quantity' => $quantity, 'synced_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    /**
     * The catalogue's supplier for the profile, found by `code`.
     *
     * P-526 had to link the two, because the row it writes is keyed by (variant, catalogue supplier) - and the
     * docblock of {@see StockSyncSupplier} says plainly that whether they point at each other "is a decision, not a
     * gap", so nothing may invent one. The deviation is therefore kept as narrow as it can be: the link is read by
     * `code`, and when no catalogue supplier carries that code the run REFUSES BY NAME instead of making one.
     *
     * A price-list run that quietly created a catalogue supplier would be the wide version of the same deviation:
     * the catalogue's six suppliers (P-14) are reference data, and a run of someone's price list is not where they
     * come from. On dev all five profiles already have their twin (measured 27.10: own, terra_incognita, gorgany,
     * travel_extreme, tramp on both sides), so this path refuses nothing that exists today.
     *
     * The throw lands in {@see ApplyRun::of()}, which rolls the transaction back and writes the run as `failed`
     * with this sentence in `error` - the catalogue is left untouched and the reason is on the screen.
     */
    public static function ensureSupplier(StockSyncSupplier $profile): int
    {
        $id = self::supplierId($profile);
        if ($id === null) {
            throw new RuntimeException('У каталозі немає постачальника з кодом «'.$profile->code.'»: прогін не створює постачальників. Додайте його в каталог і повторіть.');
        }

        return $id;
    }
}
