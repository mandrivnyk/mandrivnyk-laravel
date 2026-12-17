<?php

namespace App\Support;

/**
 * P-670: the name of a catalogue thing as the ADMIN screens say it — Ukrainian first, Russian only
 * where there is no Ukrainian yet.
 *
 * Until this card every screen spelled the order itself, and every one of them spelled it the other
 * way round (`ru ?? uk`): the catalogue tree said «Прокат палаток» while the Ukrainian translation
 * «Прокат наметів» sat in the row beside it. The data was not missing - 57 of 76 categories and 191
 * of 199 products carry a Ukrainian name (the owner's figures, 17.12) - only the order was.
 *
 * It lives here, in one place, because the drift it fixes was made of thirteen copies of two lines.
 * `App\Modules\Orders\Labels\ProductNameLabel` was already Ukrainian-first, which is the clearest
 * evidence that the convention existed and the screens had wandered from it.
 *
 * A name that is empty counts as missing, not as an answer: a row whose `name` is `''` used to be
 * returned as the label and showed a blank cell. The caller keeps its own last resort (the slug, or
 * `#id`) - this returns `null` when neither locale has words.
 *
 * NOT for the storefront, the customer's documents or the printed labels: those choose the locale of
 * the reader, not of the staff.
 */
final class LocalizedName
{
    /** @param  iterable<object{locale?: string|null, name?: string|null}>|null  $translations */
    public static function of(?iterable $translations): ?string
    {
        $byLocale = [];

        foreach ($translations ?? [] as $translation) {
            $locale = (string) ($translation->locale ?? '');
            $name = (string) ($translation->name ?? '');

            if (trim($name) !== '' && ! isset($byLocale[$locale])) {
                $byLocale[$locale] = $name;
            }
        }

        return $byLocale['uk'] ?? $byLocale['ru'] ?? null;
    }
}
