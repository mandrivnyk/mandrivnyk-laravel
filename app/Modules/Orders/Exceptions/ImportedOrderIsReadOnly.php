<?php

namespace App\Modules\Orders\Exceptions;

use DomainException;

/**
 * P-85, ADR 0029: an order that came from legacy (`legacy_id` is set) is
 * viewed here until the cutover, never changed. The next `orders:import`
 * rewrites what a transition would write.
 */
final class ImportedOrderIsReadOnly extends DomainException
{
    /**
     * P-680: the message stays Ukrainian whatever the locale is (tests and the order journal read it); a screen of
     * the panel says {@see self::translated()}.
     */
    private function __construct(private readonly string $key)
    {
        parent::__construct(__($key, [], 'uk'));
    }

    public function translated(): string
    {
        return __($this->key);
    }

    public static function make(): self
    {
        return new self(
            'Статус перенесеного замовлення тут змінити не можна. Це копія зі старої адмінки, '
            .'яка до перемикання лишається системою обліку: наступний імпорт не прийме змінений статус. '
            .'Так буде до перемикання: коли замовлення перестануть імпортуватися з легасі, перехід відкриється. '
            .'Виправити зараз — у старій адмінці (Webasyst) прокату: статус приїде сюди наступним імпортом. '
            .'А замовлення, створене в цій адмінці, змінює статус тут як звичайно.'
        );
    }

    /** P-132: the same border, for the content of the order (lines, dates, client, discount). */
    public static function forEdit(): self
    {
        return new self(
            'Перенесене замовлення тут редагувати не можна. Це копія зі старої адмінки, '
            .'яка до перемикання лишається системою обліку: наступний імпорт перепише будь-яку правку. '
            .'Так буде до перемикання: коли замовлення перестануть імпортуватися з легасі, редагування відкриється. '
            .'Виправити зараз — у старій адмінці (Webasyst) прокату: зміна приїде сюди наступним імпортом. '
            .'А замовлення, створене в цій адмінці, редагується тут як звичайно: рядки, дати, клієнт, знижка.'
        );
    }
}
