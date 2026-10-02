<?php

namespace App\Modules\Customers\Filament;

use App\Modules\Customers\Etl\PhoneKey;
use Illuminate\Database\Eloquent\Builder;

/**
 * docs/tasks/P-66-phone-search.md: one search for both lists (clients and
 * orders) instead of Filament's per-column word splitting.
 *
 * A name is words in any order; a phone is one numeric quantity and must not
 * be cut into pieces ("+38 (067) 123-45-67" is not three fragments). So the
 * query is classified first and then searched in the way its kind needs.
 */
final class ClientSearch
{
    /**
     * The one sign: digits outnumber letters. "+38 (067) 123-45-67" and
     * "067 123" have no letters; "Олена 067" has more letters than digits.
     * An empty or digitless query is never a phone.
     */
    public static function looksLikePhone(string $search): bool
    {
        $digits = preg_match_all('/\d/u', $search);
        $letters = preg_match_all('/\p{L}/u', $search);

        return $digits > 0 && $digits > $letters;
    }

    /** Applies the search to a query over `clients`. */
    public static function apply(Builder $clients, string $search): Builder
    {
        $search = trim($search);

        if ($search === '') {
            return $clients;
        }

        if (self::looksLikePhone($search)) {
            return $clients->where(function (Builder $q) use ($search): void {
                // The key rule is PhoneKey's (digits only, the last nine); it is
                // not repeated here. Under nine digits there is no whole key, so
                // the digits are looked for inside the keys (no trunk zero there).
                $key = PhoneKey::of($search);
                $digits = preg_replace('/\D+/', '', $search) ?? '';

                $q->where('phone', 'like', "%{$search}%");

                if ($key !== null) {
                    $q->orWhere('phone_key', $key);
                } else {
                    $fragment = ltrim($digits, '0');
                    if ($fragment !== '') {
                        $q->orWhere('phone_key', 'like', "%{$fragment}%");
                    }
                }
            });
        }

        // Name: every word must be found, in any order (Filament's own default).
        foreach (preg_split('/\s+/u', $search, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            $clients->where('name', 'like', "%{$word}%");
        }

        return $clients;
    }
}
