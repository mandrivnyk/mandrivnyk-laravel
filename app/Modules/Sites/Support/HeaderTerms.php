<?php

namespace App\Modules\Sites\Support;

use App\Modules\Rental\Models\CurrentShopSetting;
use App\Modules\Rental\Settings\PickupPlace;

/**
 * P-549: the lines of terms the header says on every page, as the live site does - where to pick up, how it is brought,
 * what is paid for.
 *
 * - the FIRST is not typed anywhere. Its town has one source, the address of the location `shop` ({@see PickupPlace}, P-390),
 *   and the words around it are the very ones the checkout step uses (`sites.checkout.pickup_place`), so the header, the
 *   checkout and the structured data cannot name different towns. It follows the switch the pickup sentences of the category
 *   pages already follow (`sites.landings.pickup`): off, and the site says nothing of pickup anywhere. No town, no line.
 * - the other two are the owner's, from the shop settings, one per language ({@see CurrentShopSetting::terms()}).
 *
 * A line nobody has typed is not in the list: the header leaves no place for it.
 */
final class HeaderTerms
{
    /** @return list<string> */
    public static function lines(string $locale): array
    {
        $town = config('sites.landings.pickup') ? PickupPlace::town() : null;
        $pickup = $town === null ? [] : [__('sites.checkout.pickup_place', ['town' => $town], $locale)];

        return [...$pickup, ...app(CurrentShopSetting::class)->terms($locale)];
    }
}
