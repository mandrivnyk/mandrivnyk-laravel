<?php

namespace App\Modules\Sites\Support;

use Illuminate\Http\Request;

/**
 * P-589: the three lists a visitor keeps without an account - what he marked, what he compares, what he looked at.
 *
 * They live in a COOKIE and nowhere else: no row, no session, no account (P-590/591/592 decide that, and the reason
 * is legacy's own - `shop_favorites`, `shop_compare`, `shop_viewed`, a comma-separated list of product ids, newest
 * first, path `/`, thirty days). The names are legacy's, spelling and all (`favorites`, not `favourites`): a visitor
 * who comes from the live site keeps his list, and that is worth more than our spelling.
 *
 * Why this class exists rather than three readings of `request()->cookie()`: the value is written by a SCRIPT in the
 * visitor's browser, so it is the one thing on the storefront that is neither ours nor the database's. It is read
 * here once, strictly - digits only, no repeats, the newest first, at most LIMIT of them - and everything else
 * (the bar's counters P-589, the three pages P-590/591/592) is handed a clean list of ids.
 *
 * It must also stay READABLE. Laravel's EncryptCookies would try to decrypt a cookie a script wrote, fail, and hand
 * the page a null - so these three names are named in `bootstrap/app.php` as the cookies that are not encrypted.
 * That is the whole of the exception: it is a public list of product ids, there is nothing in it to hide, and a
 * forged one shows the forger his own list of our own published products.
 */
final class GuestLists
{
    /** Legacy's own cookie names (supreme.shop.js `pSetList`), kept byte for byte. */
    public const FAVOURITES = 'shop_favorites';

    public const COMPARE = 'shop_compare';

    public const VIEWED = 'shop_viewed';

    /** @var list<string> */
    public const COOKIES = [self::FAVOURITES, self::COMPARE, self::VIEWED];

    /**
     * P-590: the name of each list as the storefront calls it - the node of the bottom bar, the last segment of its
     * address and the `data-list` a script writes. One map, so a page, a counter and a button cannot mean three
     * different things by «viewed».
     *
     * @var array<string, string>
     */
    public const LISTS = [
        'favourites' => self::FAVOURITES,
        'compare' => self::COMPARE,
        'viewed' => self::VIEWED,
    ];

    /** The cookie a list is kept in, or null for a name that is no list of ours. */
    public static function cookieOf(string $list): ?string
    {
        return self::LISTS[$list] ?? null;
    }

    /**
     * How many ids a list keeps. Legacy's own ceiling for `shop_viewed` (supreme.shop.js: `var limit = 100`),
     * taken for all three: a cookie is 4 KB by convention, and a hundred ids of five digits is a tenth of that.
     */
    public const LIMIT = 100;

    /** How long the cookie lives, in days - legacy's `expires: 30`. */
    public const DAYS = 30;

    /**
     * Longest value we will even look at. A browser will not send more than ~4 KB, but the value comes from
     * outside, so the bound is said here and not assumed.
     */
    private const MAX_LENGTH = 4096;

    /**
     * The ids of one list, newest first, without repeats.
     *
     * @return list<int>
     */
    public static function ids(string $cookie, ?Request $request = null): array
    {
        $value = ($request ?? request())->cookie($cookie);
        if (! is_string($value) || $value === '' || strlen($value) > self::MAX_LENGTH) {
            return [];
        }

        $ids = [];
        foreach (explode(',', $value) as $token) {
            $token = trim($token);
            // Digits only, and a leading zero is not an id: `01` and `1` would count as two of the same product.
            if (preg_match('/^[1-9][0-9]{0,9}$/', $token) !== 1) {
                continue;
            }
            $ids[(int) $token] = true;
            if (count($ids) >= self::LIMIT) {
                break;
            }
        }

        return array_map('intval', array_keys($ids));
    }

    /**
     * P-591: is this product on that list already? The button has to be drawn in its state by the SERVER - a
     * button that arrives wrong and is corrected by a script flickers, and on a cached page it would simply lie.
     */
    public static function has(string $cookie, int $id, ?Request $request = null): bool
    {
        return in_array($id, self::ids($cookie, $request), true);
    }

    /** How many ids the list holds - what the bar's counter shows. No cookie, or a spoiled one, is a zero. */
    public static function count(string $cookie, ?Request $request = null): int
    {
        return count(self::ids($cookie, $request));
    }
}
