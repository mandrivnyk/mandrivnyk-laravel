<?php

namespace App\Modules\Rental\Etl;

/**
 * P-310: the product slugs production renamed after our legacy dump was taken.
 *
 * On 2026-09-22 production ran `legacy/prokat/tools/seo/kotelok-product-urls.sql`: two Fire Maple
 * pots lost the spaces and the Cyrillic "Kha" in their URLs (the former URLs keep working there
 * through shopProkatLegacyRedirect, 301 to the new ones). Our dump is older, so the importer would
 * bring the old slugs back on every run. The oracle for storefront addresses is the production
 * snapshot of P-03 (`docs/seo/prokat.mandrivnyk.kiev.ua-2026-09-22.json`), not the dump.
 *
 * The list is named, never computed: lower-casing or transliterating slugs in general would send
 * 50 live, indexed capitalised addresses away from their canonical form (P-304). It mirrors the
 * guard of the SQL file (`AND url = <old>`): a renamed slug applies only while the dump still
 * carries the old form, so a refreshed dump (which carries the new one) passes through untouched.
 * Do not edit the dump - that is a conversation with the owner.
 *
 * A third rename is caught by `rental:catalogue:slugs:verify` / SnapshotSlugGuardTest, not by a customer.
 */
final class RenamedProductSlugs
{
    /**
     * legacy product id => [slug in the dump, slug in the snapshot]. The Cyrillic letter is written
     * as an escape (U+0425) so that it cannot be mistaken for a Latin X in an editor.
     *
     * @var array<int, array{from: string, to: string}>
     */
    public const RENAMES = [
        415 => ['from' => 'kotelok-Fire Maple FMC-212-M-na-2-8-L', 'to' => 'kotelok-fire-maple-fmc-212-m-na-2-8-l'],
        458 => ['from' => "kotelok-fire-maple--FMC-\u{0425}202-1-7L", 'to' => 'kotelok-fire-maple-fmc-x202-1-7l'],
    ];

    /** The slug to store for a legacy product: the renamed one while the dump is behind, else the dump's own. */
    public static function slugFor(int $legacyId, string $dumpUrl): string
    {
        $rename = self::RENAMES[$legacyId] ?? null;

        return $rename !== null && $dumpUrl === $rename['from'] ? $rename['to'] : $dumpUrl;
    }

    /** The current slug for a retired form, compared byte for byte; `null` when the slug is not a retired form. */
    public static function movedTo(string $slug): ?string
    {
        foreach (self::RENAMES as $rename) {
            if ($slug === $rename['from']) {
                return $rename['to'];
            }
        }

        return null;
    }

    /**
     * P-357: the same question asked with legacy's key (`productIdForSlug()`, line 77 of
     * `shopProkatLegacyRedirect.class.php`): a spelling with `+`, `%20`, a line break, a capital or
     * a Latin "x" for the Cyrillic one finds the retired form too. The key is of the MAP: it
     * changes nothing in an address, and {@see self::movedTo()} stays byte for byte.
     */
    public static function movedToByKey(string $slug): ?string
    {
        $key = LegacyAddressKey::of($slug);
        if ($key === '') {
            return null;
        }
        foreach (self::RENAMES as $rename) {
            if (LegacyAddressKey::of($rename['from']) === $key) {
                return $rename['to'];
            }
        }

        return null;
    }
}
