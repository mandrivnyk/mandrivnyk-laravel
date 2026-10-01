<?php

namespace App\Modules\Customers\Etl;

/**
 * `clients.phone_key` — docs/architecture/clients-schema.md: digits only, the
 * last nine. A phone with fewer than nine digits (short, junk, empty) yields
 * **no key**: a seven-digit fragment would match unrelated people, and the
 * column is `varchar(9)`. Such a contact still keeps its raw `phone`, and
 * simply can never be merged (P-55).
 */
final class PhoneKey
{
    public static function of(?string $phone): ?string
    {
        $digits = preg_replace('/\D+/', '', $phone ?? '');

        return strlen($digits) >= 9 ? substr($digits, -9) : null;
    }
}
