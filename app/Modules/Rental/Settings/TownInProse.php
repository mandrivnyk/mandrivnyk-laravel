<?php

namespace App\Modules\Rental\Settings;

use Filament\Notifications\Notification;

/**
 * P-396: the ONE list of the language-file entries that name the town in WORDS, in a case or behind an
 * abbreviation ("at <town>", "в <town>", "м. <town> (…)"). No literal of the town may stand in this file.
 *
 * The town itself has one source (`PickupPlace`, P-390). These sentences cannot follow it: the name stands in a
 * case, and nothing here declines a name read from data (ADR 0014, deviation 8). So the list exists to inform:
 * the notice on the "Локації" screen prints it when the town changes, and the guard test
 * (`TownInProseGuardTest`) asserts that what `lang/` really contains is exactly this list. Both read THIS constant.
 *
 * Each entry is `<locale>.<file>.<dotted key>`, a key and not the text. Adding a sentence with the town to `lang/`
 * means adding its key here; the guard turns red until it is done.
 */
final class TownInProse
{
    public const KEYS = [
        'uk.landings.pickup.delivery',
        'uk.landings.pickup.order',
        'ru.landings.pickup.delivery',
        'ru.landings.pickup.order',
        'uk.home.faq.items.0.1',
        'uk.home.faq.items.0.2',
        'uk.category_seo.pickup_address',
        'ru.category_seo.pickup_address',
    ];

    /** The sentence the notice carries: the list, or - for an empty list - the news that it is empty. */
    public static function sentence(array $keys = self::KEYS): string
    {
        return $keys === []
            ? __('Перелік порожній: жоден текст у lang/ більше не названий переліком. Перевірте, чи це навмисно.')
            : __('Місто названо словами (у відмінку) в таких текстах lang/, з даних вони не підставляються. Перекладіть їх вручну: :keys.', ['keys' => implode('; ', $keys)]);
    }

    /** Sent when the town of the pickup place differs between the two readings, even if one of them is none. */
    public static function announceIfChanged(?string $before, ?string $after): void
    {
        if ($before === $after) {
            return;
        }

        Notification::make()
            ->warning()
            ->persistent()
            ->title(__('Місто пункту видачі змінилось: «:before» → «:after»', ['before' => $before ?? __('не вказано'), 'after' => $after ?? __('не вказано')]))
            ->body(self::sentence())
            ->send();
    }
}
