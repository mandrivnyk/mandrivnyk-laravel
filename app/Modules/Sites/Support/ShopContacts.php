<?php

namespace App\Modules\Sites\Support;

use App\Modules\Rental\Settings\ShopPhone;

/**
 * P-421: the ways to reach the shop, assembled in ONE place for every page of the storefront (the header) and
 * the landings' contact block. Before this the landing view built the same array in its own `@php` block, so
 * the header could not use it.
 *
 * - `display` and `e164`: the shop's phone from the settings ({@see ShopPhone}, P-388), read on every call;
 * - `whatsapp` (P-549): the address of a chat on the Viber number - the live site's WhatsApp goes to the same +380936008890;
 *   made here from `viber`, so there is one number to change, not two;
 * - `viber` and `telegram`: not in the settings table, so they stay in `config('sites.contacts')`; they are a
 *   fact about the site, not about one group of pages.
 *
 * @return array{viber: string, telegram: string, whatsapp: string, display: string, e164: string}
 */
final class ShopContacts
{
    /** @return array{viber: string, telegram: string, whatsapp: string, display: string, e164: string} */
    public static function current(): array
    {
        $phone = ShopPhone::current();

        $contacts = config('sites.contacts');

        return [...$contacts, 'whatsapp' => 'https://wa.me/'.ltrim((string) $contacts['viber'], '+'), 'display' => $phone->display, 'e164' => $phone->e164];
    }
}
