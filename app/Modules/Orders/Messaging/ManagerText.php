<?php

namespace App\Modules\Orders\Messaging;

use App\Modules\Orders\Filament\OrderCardPresenter;
use App\Modules\Orders\Models\Order;

/**
 * P-376: the message the manager reads in Telegram when a request comes from the site. The manager's
 * language is Ukrainian (the admin's), whatever the buyer's was; the buyer's language is said in a word,
 * because it is the language to answer the phone in.
 *
 * The number is the one every screen writes ({@see OrderCardPresenter::numberLabel()}, short form), provisional
 * marked in words: the manager is the one who is told it will change. Plain text, no markup: a name with an
 * underscore must not break the message.
 */
final class ManagerText
{
    public static function of(Order $order, string $locale): string
    {
        $number = OrderCardPresenter::numberLabel($order->number, long: false) ?? OrderCardPresenter::NUMBER_NONE;
        $client = $order->customer;

        $rows = [
            'Нова заявка з сайту '.$number,
            'Клієнт: '.$client?->name,
            'Телефон: '.$client?->phone,
        ];
        if (trim((string) $client?->email) !== '') {
            $rows[] = 'Пошта: '.$client->email;
        }
        $rows[] = 'Мова: '.($locale === 'ru' ? 'російська' : 'українська');
        $rows[] = '';
        foreach (OrderSummary::lines($order, 'uk') as $line) {
            $rows[] = '- '.$line['name'].', '.$line['quantity'].' шт., '.$line['span'];
        }
        $delivery = OrderSummary::delivery($order, 'uk');
        if ($delivery !== null) {
            $rows[] = '';
            $rows[] = 'Доставка: '.$delivery;
        }
        if (trim((string) $order->comment) !== '') {
            $rows[] = 'Коментар: '.trim((string) $order->comment);
        }

        return implode("\n", $rows);
    }
}
