<?php

namespace App\Modules\Rental\Settings;

use App\Modules\Rental\Models\RentalShopSetting;

/**
 * P-388: the shop's phone as the page and the structured data write it, made from the ONE value the manager
 * keeps in the settings (`rental_shop_settings.phone`, free text such as "тел. 050 111 22 33").
 *
 * The table holds one spelling; the two others are the work of showing, done here and nowhere else:
 * - `display` is the national number in the groups 3-3-2-2 ("050-111-22-33"), the way the storefront has always
 *   written it;
 * - `e164` is the international form ("+380501112233") for `tel:` and for the JSON-LD `telephone`.
 * A value that is not a Ukrainian number of ten digits (or twelve, with 380) is not guessed at: `display` is the
 * text as it was typed, `e164` is "+" and its digits.
 *
 * Read on every call through {@see RentalShopSetting::current()}, which holds the row for one request only, so a
 * change saved in the admin reaches the next page.
 */
final class ShopPhone
{
    public function __construct(public readonly string $display, public readonly string $e164) {}

    public static function current(): self
    {
        return self::from((string) RentalShopSetting::current()->phone);
    }

    public static function from(string $typed): self
    {
        $digits = (string) preg_replace('/\D/', '', $typed);

        if (strlen($digits) === 12 && str_starts_with($digits, '380')) {
            $digits = substr($digits, 2);
        }

        if (strlen($digits) === 10 && $digits[0] === '0') {
            return new self(
                substr($digits, 0, 3).'-'.substr($digits, 3, 3).'-'.substr($digits, 6, 2).'-'.substr($digits, 8, 2),
                '+38'.$digits,
            );
        }

        return new self(trim($typed), '+'.$digits);
    }
}
