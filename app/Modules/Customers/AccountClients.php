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
 *     rows THE ACCOUNT ALREADY OWNS. A match: the order goes to that row, and no row is made. With several
 *     matches (a claim by P-426 may one day give an account two rows of one number) the oldest link wins.
 *     The row is NOT edited: the name and e-mail typed this time are not written over what the row holds.
 *  2. No match, because the account owns nothing yet or because the buyer typed ANOTHER number (ordering
 *     for someone else is allowed, never an error): a NEW row is made for this order, exactly as for a
 *     guest, and it is linked to the account. The buyer made the order, so the buyer sees it in the cabinet.
 *  3. A row the account does not own is NEVER taken, even when its number is the typed one. Finding an
 *     existing, unowned row by number is the claim of P-426, which proves the number first; 183 numbers are
 *     shared by several rows, 21 groups of them by different people (P-422, 2026-10-22), so a number alone
 *     proves nothing. Only a row made by this very order is linked here, and it holds nothing but this order.
 *
 * Consequence to know: a number typed for someone else becomes a row owned by this account, so that person,
 * registering later, cannot claim THAT row (a client row has one owner). It is a row of one order made by
 * someone else's hand; the owner of the project decides whether that is right (reported with P-425).
 *
 * Why not {@see Etl\ClientReconciler}: it works over legacy contacts and `client_legacy_links`, and merges
 * rows by the origin it finds there. A checkout has no origin to compare, and merging by number alone is
 * what rule 3 forbids.
 */
final class AccountClients
{
    /** The id of the account's own client row for this phone, or null when a new row must be made. */
    public static function ownedByPhone(CustomerAccount $account, string $phone): ?int
    {
        $key = PhoneKey::of($phone);
        if ($key === null) {
            return null;
        }

        $id = $account->clients()->where('clients.phone_key', $key)->orderBy('customer_account_client.id')->value('clients.id');

        return $id === null ? null : (int) $id;
    }

    public static function link(CustomerAccount $account, int $clientId): void
    {
        $account->clients()->syncWithoutDetaching([$clientId]);
    }

    /**
     * What the contacts step starts with for a signed-in buyer: the name and phone of the row first linked
     * to the account (the buyer's own number, not one typed for a friend later), the account's e-mail. A buyer
     * with no order yet gets the account's name and e-mail and an empty phone.
     *
     * @return array{name: string, phone: string, email: string}
     */
    public static function contactsFor(CustomerAccount $account): array
    {
        /** @var Client|null $own */
        $own = $account->clients()->orderBy('customer_account_client.id')->first();

        return [
            'name' => (string) ($own?->name ?: $account->name),
            'phone' => (string) ($own?->phone ?? ''),
            'email' => (string) $account->email,
        ];
    }
}
