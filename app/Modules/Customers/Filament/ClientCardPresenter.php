<?php

namespace App\Modules\Customers\Filament;

use App\Modules\Customers\Enums\ClientSource;

/**
 * docs/tasks/P-61-clients-admin.md: labels for the read-only client screen.
 * An absent value is emptiness (the caller prints nothing or a muted note),
 * never a dash standing in for data and never an invented city.
 */
final class ClientCardPresenter
{
    public static function siteLabel(ClientSource|string|null $site): string
    {
        $value = $site instanceof ClientSource ? $site->value : $site;

        return match ($value) {
            null => '',
            'prokat' => __('прокат'),
            'shop' => __('магазин'),
            default => $value,
        };
    }

    /**
     * P-66: for a client with a shop origin and no orders, the zero means
     * "the shop database is not migrated yet", not "never ordered".
     * Uses the already loaded `legacyLinks` and `orders_count`.
     */
    public static function zeroOrdersNote(object $client): ?string
    {
        if ((int) ($client->orders_count ?? 0) !== 0) {
            return null;
        }

        foreach ($client->legacyLinks as $link) {
            if ($link->source === ClientSource::Shop || $link->source === 'shop') {
                return __('замовлення в базі магазину, ще не перенесені');
            }
        }

        return null;
    }

    /** "прокат #1234, магазин #567" for a glued client. */
    public static function origins(iterable $links): string
    {
        $parts = [];
        foreach ($links as $link) {
            $parts[] = self::siteLabel($link->source).' #'.$link->legacy_contact_id;
        }

        return implode(', ', $parts);
    }

    /** Address parts the client really has, joined; '' when none. */
    public static function address(object $client): string
    {
        return implode(', ', array_filter(
            [$client->zip, $client->country, $client->region, $client->city, $client->street],
            fn ($part) => $part !== null && trim((string) $part) !== '',
        ));
    }
}
