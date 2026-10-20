<?php

namespace App\Modules\Rental\Settings;

use App\Modules\Rental\Models\Location;

/**
 * P-390: the town where the gear is collected, read from the ONE place that holds it: the address of the
 * location `shop` (the field the manager already edits on the "Локації" screen). The checkout step and the
 * organisation's structured data both ask here; neither carries the name as a literal.
 *
 * The seeded value carries the Ukrainian abbreviation glued to the name. The word before the name belongs to the
 * language of the page ("м." / "г."), so it is cut off here: `town()` is the bare name, and the language file
 * puts its own prefix before it. A value that is already bare is returned as it is. Read on every call, so a
 * change saved in the admin reaches the next page. No such location, or an empty address: null.
 */
final class PickupPlace
{
    public const LOCATION_CODE = 'shop';

    public static function town(): ?string
    {
        $address = Location::query()->where('code', self::LOCATION_CODE)->value('address');
        $town = trim((string) preg_replace('/^\s*(?:м|г)\.\s*/u', '', (string) $address));

        return $town === '' ? null : $town;
    }
}
