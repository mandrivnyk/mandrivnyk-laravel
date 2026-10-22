<?php

namespace App\Modules\Customers;

use App\Modules\Customers\Etl\PhoneKey;
use App\Modules\Customers\Models\Client;
use App\Modules\Customers\Models\CustomerAccount;

/**
 * P-425: which client row an order placed while signed in belongs to, and what the checkout fills in for
 * the signed-in buyer. The account REFERS to client rows (`customer_account_client`, P-423); this class is
 * the only place that decides which of them an order lands on.
 *
 * THE RULE, in words (the card asks for it to be written, not left to the code):
 *
 *  1. The typed phone is compared, by {@see PhoneKey} (the last nine digits), with the phones of the client
 *     rows THE ACCOUNT'S OWN ORDERS STAND ON (`orders.placed_by_account_id` = the account). A match: the new
 *     order goes to that row, and no row is made. With several matches the row of the earliest order wins.
 *     The row is NOT edited: the name and e-mail typed this time are not written over what the row holds.
 *  2. No match: a NEW row is made for the order, exactly as for a guest, and nothing is linked. The row is free:
 *     whoever it describes can claim it later (P-426). This holds for the FIRST order too, so a first order
 *     typed with someone else's number does not lock that person's row.
 *  3. A row found ONLY by its number is NEVER taken, even when it is the typed one. Finding an existing row by
 *     number is the claim of P-426, which proves the number first; 183 numbers are shared by several rows, 21
 *     groups of them by different people (P-422, 2026-10-22), so a number alone proves nothing. What rule 1
 *     takes is not such a row but one that THIS account's own order made: an origin a number does not give.
 *  4. Ordering for someone else is allowed, never an error (rule 2). The buyer does not lose the order: it
 *     remembers the account that placed it, and the cabinet reads both ways ({@see AccountOrders}), each once.
 *
 * Ownership of a row comes from ONE place only: the proven claim (P-426, `customer_account_client`). Placing an
 * order never writes to that table.
 *
 * WHAT CHANGED against P-428 (owner's decision of 2026-10-22, ADR 0036): P-428 still linked the account's FIRST
 * row at checkout (its rule 2), so a first order typed with someone else's number made that row "the buyer's"
 * and the real holder of the number could never claim it. Cancelled: that link, and with it the idea that
 * checkout gives ownership at all; the account's rows are now looked up among the rows its own orders stand on
 * ({@see ownedByPhone}), and the contacts are read from its earliest order. Kept: rule 3 word for word (a row
 * found only by number is never taken), the free row for another number, `placed_by_account_id`, the cabinet,
 * the table and its UNIQUE(client_id) (now the claim's alone). Not moved: `customer_account_client` held no
 * links when this changed (measured 2026-10-22), so no row had to be re-assigned.
 * Earlier, P-425 linked EVERY new row to the account; P-428 narrowed that to the first row; P-429 to none.
 *
 * Why not {@see Etl\ClientReconciler}: it works over legacy contacts and `client_legacy_links`, and merges
 * rows by the origin it finds there. A checkout has no origin to compare, and merging by number alone is
 * what rule 3 forbids.
 */
final class AccountClients
{
    /** The id of the client row one of the account's own orders stands on for this phone, or null when a new row must be made. */
    public static function placedOnByPhone(CustomerAccount $account, string $phone): ?int
    {
        $key = PhoneKey::of($phone);
        if ($key === null) {
            return null;
        }

        $id = Client::query()
            ->join('orders', 'orders.customer_id', '=', 'clients.id')
            ->where('orders.placed_by_account_id', $account->getKey())
            ->where('clients.phone_key', $key)
            ->orderBy('orders.id')
            ->value('clients.id');

        return $id === null ? null : (int) $id;
    }

    /**
     * What the contacts step starts with for a signed-in buyer: the name and phone of the row the account's
     * EARLIEST order stands on (the buyer's own number, not one typed for a friend later), the account's e-mail.
     * A buyer with no order yet gets the account's name and e-mail and an empty phone.
     *
     * @return array{name: string, phone: string, email: string}
     */
    public static function contactsFor(CustomerAccount $account): array
    {
        /** @var Client|null $own */
        $own = Client::query()
            ->select('clients.*')
            ->join('orders', 'orders.customer_id', '=', 'clients.id')
            ->where('orders.placed_by_account_id', $account->getKey())
            ->orderBy('orders.id')
            ->first();

        return [
            'name' => (string) ($own?->name ?: $account->name),
            'phone' => (string) ($own?->phone ?? ''),
            'email' => (string) $account->email,
        ];
    }
}
