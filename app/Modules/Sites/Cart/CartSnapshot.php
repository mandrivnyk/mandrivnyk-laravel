<?php

namespace App\Modules\Sites\Cart;

/**
 * P-604: a cart written into a link, so a group going on a trip can agree on one set of gear.
 *
 * The owner's choice of 02.11 is a SNAPSHOT, not a shared cart: nothing is stored on the server, there
 * is no account and no live editing - the whole set travels inside the address. What travels is the
 * least that can rebuild it: a product id, the two dates, how many, and the variant if one was picked
 * (P-494); for a purchase, the id of the piece (P-507). No name, no phone, no session, nothing a person
 * could be recognised by - a link is a thing people forward, and it must carry no one with it.
 *
 * The code is base64url of compact JSON. It is not a secret and is not signed: it says only what is on
 * the public pages of the shop anyway, and anybody who edits it gets - at worst - a set the cart then
 * rebuilds from what really exists, skipping the rest in silence ({@see CartSnapshot::rebuild()}).
 */
final class CartSnapshot
{
    /** The shape is short on purpose: the whole set has to fit a link somebody can paste into a chat. */
    public const RENTALS = 'r';

    public const PIECES = 'b';

    /**
     * @param  array<string, array{product: int, from: string, to: string, quantity: int, variant?: int|null}>  $lines  as {@see CartStore::all()} holds them
     * @param  list<int>  $pieces  as {@see SaleCartStore::all()} holds them
     */
    public static function encode(array $lines, array $pieces): string
    {
        $rentals = [];
        foreach ($lines as $line) {
            $rentals[] = array_values(array_filter([
                (int) $line['product'],
                (string) $line['from'],
                (string) $line['to'],
                (int) $line['quantity'],
                $line['variant'] ?? null,
            ], static fn ($value) => $value !== null));
        }

        $json = (string) json_encode(array_filter([
            self::RENTALS => $rentals,
            self::PIECES => array_values(array_map('intval', $pieces)),
        ]), JSON_UNESCAPED_UNICODE);

        return rtrim(strtr(base64_encode($json), '+/', '-_'), '=');
    }

    /**
     * What a link says it holds - and nothing is taken on trust: a row of the wrong shape, a date that is
     * not a date, a quantity below one are dropped here, and whether the PRODUCT exists is the cart's own
     * question afterwards (P-482, P-507: the cart already skips what it cannot show).
     *
     * @return array{rentals: list<array{product: int, from: string, to: string, quantity: int, variant: int|null}>, pieces: list<int>}
     */
    public static function decode(string $code): array
    {
        $json = base64_decode(strtr($code, '-_', '+/'), true);
        $data = $json === false ? null : json_decode($json, true);
        if (! is_array($data)) {
            return ['rentals' => [], 'pieces' => []];
        }

        $rentals = [];
        foreach ((array) ($data[self::RENTALS] ?? []) as $row) {
            if (! is_array($row) || count($row) < 4) {
                continue;
            }
            [$product, $from, $to, $quantity] = array_values($row);
            if ((int) $product <= 0 || (int) $quantity < 1 || ! self::isDate((string) $from) || ! self::isDate((string) $to)) {
                continue;
            }
            $variant = isset($row[4]) && (int) $row[4] > 0 ? (int) $row[4] : null;
            $rentals[] = ['product' => (int) $product, 'from' => (string) $from, 'to' => (string) $to, 'quantity' => (int) $quantity, 'variant' => $variant];
        }

        $pieces = [];
        foreach ((array) ($data[self::PIECES] ?? []) as $id) {
            if ((int) $id > 0) {
                $pieces[] = (int) $id;
            }
        }

        return ['rentals' => $rentals, 'pieces' => array_values(array_unique($pieces))];
    }

    private static function isDate(string $value): bool
    {
        return preg_match('~^\d{4}-\d{2}-\d{2}$~', $value) === 1 && checkdate((int) substr($value, 5, 2), (int) substr($value, 8, 2), (int) substr($value, 0, 4));
    }
}
