<?php

namespace App\Modules\Sites\Catalogue;

/**
 * P-471: the documents and the forms of the deposit are stored in one language - in the shop settings and,
 * as a snapshot, in every order. This reads them in the language of the page, at SHOW time only: nothing
 * stored is rewritten. The dictionary (lang/{locale}/deposit.php) is keyed by the stored text; a text it
 * does not know (a third document the owner adds) is printed exactly as stored.
 */
final class DepositNames
{
    public static function of(string $stored): string
    {
        $names = trans('deposit.names');

        return is_array($names) && isset($names[$stored]) ? (string) $names[$stored] : $stored;
    }

    /**
     * @param  array<int, mixed>  $stored
     * @return list<string>
     */
    public static function all(array $stored): array
    {
        return array_values(array_map(fn ($name): string => self::of((string) $name), $stored));
    }
}
