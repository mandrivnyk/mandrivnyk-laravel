<?php

namespace App\Modules\Rental\Etl;

/**
 * P-357: the key by which production looks up a slug in its redirect maps - `normalizeSlug()` in
 * `legacy/prokat/wa-apps/shop/plugins/prokat/lib/classes/shopProkatLegacyRedirect.class.php`
 * (lines 94-99; the comment above it, lines 89-93, gives the reason): lower case, the Cyrillic
 * "х" read as the Latin "x", and everything but `[a-z0-9]` dropped, because the former slugs
 * "reach the storefront in different spellings (%20, "+", line breaks)".
 *
 * **This is the key of a MAP, not a normalisation of an address (P-310).** It is applied only to
 * look a slug up in a named, frozen list ({@see RenamedProductSlugs::movedToByKey()},
 * `RetiredHiddenProductAddresses`); the address that comes back is the list's own, never a
 * rewrite of what was asked. A slug that is a real record is found by the column and never reaches
 * a key.
 *
 * Legacy decodes the slug twice (the plugin runs `rawurldecode` on the current URL, `normalizeSlug`
 * runs it again, line 96, together with `+` -> space). Laravel hands a route parameter over decoded
 * once, so the decode here is the second of legacy's two.
 */
final class LegacyAddressKey
{
    public static function of(string $slug): string
    {
        $slug = mb_strtolower(str_replace('+', ' ', rawurldecode($slug)), 'UTF-8');
        $slug = str_replace("\u{0445}", 'x', $slug);

        return (string) preg_replace('/[^a-z0-9]+/', '', $slug);
    }
}
