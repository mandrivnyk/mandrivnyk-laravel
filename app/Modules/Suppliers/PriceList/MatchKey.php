<?php

namespace App\Modules\Suppliers\PriceList;

/**
 * P-486: the price list's key as it is COMPARED, carried over from
 * `shopStocksyncSupplierPolicy::normalizeKey()`. Suppliers write one article several ways - FMC 212M,
 * FMC-212 M - so neither spaces nor any kind of dash are significant in the key, and `1234.0` is the
 * barcode `1234` that Excel wrote as a number.
 *
 * The value FROM THE FILE is never changed: the row keeps its own `key` for a person to read, and this
 * is only what the matching compares. Which catalogue field it is compared WITH is P-488's question.
 */
class MatchKey
{
    public static function normalize(?string $value): string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return '';
        }
        $value = (string) preg_replace('~[\s\x{00a0}\-‐‑‒–—]+~u', '', $value);
        if (preg_match('~^(\d+)\.0+$~', $value, $found)) {
            $value = $found[1];
        }

        return mb_strtoupper($value, 'UTF-8');
    }
}
