<?php

namespace App\Modules\Rental\Labels;

use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Filament\OrderCardPresenter;
use App\Modules\Rental\Enums\BookingStatus;

/**
 * P-104: the caption of a booking status. Not a second list of words: five of
 * the six rungs are the order's own (same string value), so their words come
 * from {@see OrderCardPresenter}, which asks the `order_status_labels` table
 * (P-91). Rename "Здано" in the settings and this reads the same on the order
 * card and on the issuance screen (P-84: one name, one source).
 *
 * `cancelled` is the one value an order has no rung for, so it has no row to
 * read. Its words are fixed here, in code, like the code itself: the owner
 * cannot rename them, and the card of an order never shows them.
 */
final class BookingStatusLabel
{
    public const CANCELLED = ['uk' => 'Скасовано', 'ru' => 'Отменено'];

    private const CANCELLED_COLOR = 'danger';

    public static function label(BookingStatus $status): string
    {
        $order = self::orderRung($status);

        if ($order !== null) {
            return OrderCardPresenter::statusLabel($order);
        }

        return self::CANCELLED[app()->getLocale() === 'ru' ? 'ru' : 'uk'];
    }

    public static function color(BookingStatus $status): ?string
    {
        $order = self::orderRung($status);

        return $order !== null ? OrderCardPresenter::statusColor($order) : self::CANCELLED_COLOR;
    }

    public static function icon(BookingStatus $status): ?string
    {
        $order = self::orderRung($status);

        return $order !== null ? OrderCardPresenter::statusIcon($order) : null;
    }

    /** @return array<string, string> value => caption, for a filter */
    public static function options(): array
    {
        $options = [];
        foreach (BookingStatus::cases() as $status) {
            $options[$status->value] = self::label($status);
        }

        return $options;
    }

    private static function orderRung(BookingStatus $status): ?OrderStatus
    {
        return OrderStatus::tryFrom($status->value);
    }
}
