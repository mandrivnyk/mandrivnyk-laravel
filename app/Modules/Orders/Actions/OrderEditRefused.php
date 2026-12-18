<?php

namespace App\Modules\Orders\Actions;

use App\Support\PanelMessage;
use InvalidArgumentException;
use Throwable;

/**
 * P-132: an edit {@see EditOrder} will not write. The screen's form stops most
 * of these first; they are here for a request that skipped the form.
 */
final class OrderEditRefused extends InvalidArgumentException
{
    /** P-239: where to go instead; the form's warning under a line of such a booking says the same words ({@see fleetWarning()}). */
    public const FLEET_WAYS = 'Дату повернення посуньте на екрані «Видача й повернення» дією «Продовжити» '
        .'(поки річ на руках у клієнта). Якщо видали помилково — там само «Скасувати видачу»: після цього позицію знову можна змінювати тут.';

    /**
     * P-680: the message stays Ukrainian whatever the locale is (tests, logs and the order journal read it), and
     * {@see self::translated()} is what a screen of the panel says. `$key` is the Ukrainian sentence with `:name`
     * holes, exactly as `lang/admin/uk.json` keys it.
     *
     * @param  array<string, string>  $replace
     */
    private function __construct(private readonly string $key, private readonly array $replace = [])
    {
        parent::__construct(__($key, $replace, 'uk'));
    }

    /** P-680: the sentence in the panel's language. A refused action (`:action`) is itself a sentence of the panel. */
    public function translated(): string
    {
        $replace = $this->replace;
        if (isset($replace['action'])) {
            $replace['action'] = __($replace['action']);
        }

        return __($this->key, $replace);
    }

    /**
     * P-680: what a catch block in the panel puts on the screen. A refusal that carries `translated()` - the
     * {@see PanelMessage} trait - speaks the panel's language; any other exception keeps its own
     * words, which is what we want for one that comes from somewhere else entirely.
     */
    public static function shown(Throwable $e): string
    {
        return method_exists($e, 'translated') ? $e->translated() : $e->getMessage();
    }

    /** P-239: shown under a line whose booking has fleet history, before anything is typed or saved. */
    public static function fleetWarning(): string
    {
        return 'Ця позиція вже в парку (є видача чи повернення): її дати й склад тут не зберігаються. '.self::FLEET_WAYS;
    }

    public static function noLines(): self
    {
        return new self('У замовленні має лишитися хоча б одна позиція: останню прибрати не можна.');
    }

    public static function discountWithoutReason(): self
    {
        return new self('Знижка без причини не зберігається: вкажіть причину (студент, військовий, постійний клієнт, інше).');
    }

    public static function badDiscount(): self
    {
        return new self('Сума знижки — число від нуля, не більше чотирьох знаків після коми.');
    }

    public static function discountAboveSum(string $itemsSum, string $discount): self
    {
        return new self('Знижка :discount грн більша за суму позицій :sum грн: замовлення не може коштувати менше за нуль. Знижка не зберігається — зменште її (рівна сумі — можна).', ['discount' => $discount, 'sum' => $itemsSum]);
    }

    /** P-205: {@see OrderTotal::set()}; $action names what was being done, the figures are in hryvnias as the person reads them. */
    public static function totalBelowZero(string $action, string $was, string $would): self
    {
        return new self(':action: замовлення не може коштувати менше за нуль. Сума була б :would грн (було :was грн). Нічого не змінено; зменште знижку, а тоді міняйте.', ['action' => $action, 'would' => $would, 'was' => $was]);
    }

    public static function unknownReason(): self
    {
        return new self('Невідома причина знижки.');
    }

    public static function badCustomDeposit(): self
    {
        return new self('Індивідуальна застава — число від нуля, не більше двох знаків після коми.');
    }

    public static function customDepositNote(): self
    {
        return new self('Індивідуальна застава без пояснення не зберігається: напишіть, що саме погоджено (не довше 2000 знаків).');
    }

    public static function foreignLine(): self
    {
        return new self('Позиція не належить цьому замовленню.');
    }

    public static function clientChoice(): self
    {
        return new self('Клієнта або замінюють іншим, або виправляють на місці — не обидва способи разом.');
    }

    public static function clientNeedsNameAndPhone(): self
    {
        return new self('У клієнта мають лишитися імʼя й телефон.');
    }

    public static function bookingInFleet(): self
    {
        return new self('Позицію з видачею чи поверненням у парку тут змінити або прибрати не можна: це дані парку, а не замовлення. '.self::FLEET_WAYS);
    }

    public static function importedClient(): self
    {
        return new self(
            'Цього клієнта тут виправити не можна: він перенесений зі старої адмінки, яка до перемикання '
            .'лишається системою обліку, і наступний імпорт клієнтів поверне старі імʼя й телефон. '
            .'Виправити зараз — у старій адмінці (Webasyst) прокату; або виберіть у замовленні іншого клієнта.'
        );
    }
}
