<?php

namespace App\Modules\Orders\Numbering;

use App\Modules\Rental\Models\RentalShopSetting;
use Illuminate\Support\Facades\DB;

/**
 * docs/tasks/P-93-shop-settings.md: the number of an order is a number in
 * `orders.number` (P-98: not `id`, not `legacy_id`); what the client reads (`#1002050`) is that number put
 * through the format from the settings. The prefix is never written to data.
 *
 * Search goes the other way: `2050`, `#1002050` and `1002050` all name the
 * same order, so a query yields every number it could mean.
 */
final class OrderNumber
{
    /**
     * P-217: an order of ours gets a provisional number from a range legacy
     * cannot reach. Legacy numbers are its own `shop_order.id`: 2 047 rows,
     * ids 1..2047 without gaps (measured 2026-10-11), at most 565 a year (2023).
     * To meet 100 000 it would have to take 97 953 more orders, 173 years at
     * that peak. A literal on purpose (P-99): the cutover renumbering counts
     * from the largest migrated number, not from this.
     */
    public const PROVISIONAL_FROM = 100000;

    public static function isProvisional(?int $number): bool
    {
        return $number !== null && $number >= self::PROVISIONAL_FROM;
    }

    /**
     * The next provisional number: one after the largest already issued in the
     * range, read under a lock. The unique index on `orders.number` still
     * fails loudly if two issuers ever meet. Call inside a transaction.
     */
    public static function nextProvisional(): int
    {
        $last = DB::table('orders')->where('number', '>=', self::PROVISIONAL_FROM)->lockForUpdate()->max('number');

        return $last === null ? self::PROVISIONAL_FROM : (int) $last + 1;
    }

    /**
     * P-449: the number is taken FIRST in a transaction, before any plain read, and by queueing on one row
     * (`order_number_lock`), not on the range of `orders`.
     *
     * First: under REPEATABLE READ the first plain read pins the snapshot, and a locking read after it that meets a
     * row another request committed since is refused with 1020 "Record has changed since last read" (MariaDB 11.8,
     * snapshot isolation on). A locking read as the very first statement pins nothing, waits for the previous
     * holder to commit and sees what it wrote.
     *
     * One row: locking the range of `orders` above the provisional line instead gave 1213 deadlocks (all gap locks
     * agree with each other, then every insert waits on someone else's gap).
     *
     * The lock lasts to the end of the transaction, so the later {@see self::nextProvisional()} of the same
     * transaction reads under it. Call inside a transaction, before anything else is read; calling again is harmless.
     */
    public static function holdTheCounter(): void
    {
        if (DB::table('order_number_lock')->where('id', 1)->lockForUpdate()->exists()) {
            return;
        }

        // The row is made by the migration; a base without it is mended here, then locked like any other.
        DB::table('order_number_lock')->insertOrIgnore(['id' => 1]);
        DB::table('order_number_lock')->where('id', 1)->lockForUpdate()->exists();
    }

    public static function format(?int $number, ?string $format = null): ?string
    {
        if ($number === null) {
            return null;
        }

        // P-370: the prefix is the shop's format of a number the shop has issued; a provisional
        // number is not yet the shop's, so it is shown bare (100000, not #100100000).
        if (self::isProvisional($number)) {
            return (string) $number;
        }

        $format ??= RentalShopSetting::current()->order_number_format;

        if (! str_contains($format, RentalShopSetting::ORDER_ID_PLACEHOLDER)) {
            return (string) $number;
        }

        return str_replace(RentalShopSetting::ORDER_ID_PLACEHOLDER, (string) $number, $format);
    }

    /**
     * Numbers a search query may mean: as typed, and with the format's prefix
     * and suffix taken off (with or without the leading `#`). Empty when the
     * query is not a number at all.
     *
     * @return list<int>
     */
    public static function candidates(string $search, ?string $format = null): array
    {
        $query = trim($search);
        $format ??= RentalShopSetting::current()->order_number_format;

        $found = [];

        if (preg_match('/^#?(\d{1,18})$/', $query, $m) === 1) {
            $found[] = (int) $m[1];
        }

        $parts = explode(RentalShopSetting::ORDER_ID_PLACEHOLDER, $format, 2);
        if (count($parts) === 2) {
            [$prefix, $suffix] = $parts;
            foreach (array_unique([$prefix, ltrim($prefix, '#')]) as $head) {
                if ($head === '' && $suffix === '') {
                    continue;
                }
                $pattern = '/^'.preg_quote($head, '/').'(\d{1,18})'.preg_quote($suffix, '/').'$/iu';
                if (preg_match($pattern, $query, $m) === 1) {
                    $found[] = (int) $m[1];
                }
            }
        }

        // P-370: no order has a number below 1; the prefix `100` stripped from `100000` leaves `000`.
        return array_values(array_unique(array_filter($found, fn (int $n): bool => $n >= 1)));
    }
}
