<?php

namespace App\Modules\Orders\Messaging;

use App\Modules\Orders\Enums\DeliveryMethod;
use App\Modules\Orders\Models\Order;
use App\Modules\Rental\Models\RentalBooking;
use App\Modules\Rental\ShopTime;

/**
 * P-376: what was asked for, in words a letter and a message both use: the lines (name in the given language,
 * the dates in the one spelling every screen takes ({@see ShopTime::span()}), quantity as the buyer typed it) and where it goes. Nothing about the park, ever: no capacity, no
 * collision, no other model (ADR 0010) - this class does not look at them.
 */
final class OrderSummary
{
    /** @return list<array{name: string, span: string, quantity: int}> */
    public static function lines(Order $order, string $locale): array
    {
        $lines = [];
        $bookings = RentalBooking::query()->where('order_id', $order->id)->with('product.translations')->orderBy('id')->get();

        foreach ($bookings as $booking) {
            $translations = $booking->product->translations;
            $lines[] = [
                'name' => $translations->firstWhere('locale', $locale)?->name
                    ?? $translations->firstWhere('locale', $locale === 'uk' ? 'ru' : 'uk')?->name
                    ?? $booking->product->slug,
                'span' => ShopTime::span($booking->date_from, $booking->date_to),
                'quantity' => (int) $booking->quantity,
            ];
        }

        return $lines;
    }

    /** One line of words for the way the order is received, or null when nobody said. */
    public static function delivery(Order $order, string $locale): ?string
    {
        $method = $order->delivery_method;
        if ($method === null) {
            return null;
        }

        $parts = match ($method) {
            DeliveryMethod::Pickup => [],
            DeliveryMethod::NovaPoshtaBranch => [$order->delivery_city, $order->delivery_branch_name, $order->delivery_branch_address],
            DeliveryMethod::Address => [$order->delivery_city, $order->delivery_address],
        };
        $where = implode(', ', array_filter($parts, fn ($p) => $p !== null && $p !== ''));
        $word = __('order_mail.delivery.'.$method->value, [], $locale);

        return $where === '' ? $word : $word.': '.$where;
    }
}
