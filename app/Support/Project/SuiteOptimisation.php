<?php

namespace App\Support\Project;

/**
 * P-501: the story of what the suite cost and what was done about it, for the Розробка screen.
 *
 * A NOTE ON THE RULE OF THAT SCREEN, because this class breaks its letter on purpose. Everywhere else
 * a number is read every time and never typed (ADR 0030 §3, P-378: a typed number drifts and nobody
 * notices). These numbers CANNOT be read: they are measurements of a run that happened once, on a
 * named day, against a tree that has moved since. So they are typed - and every one of them carries
 * the date it was taken and the card that holds its proof, which is the whole of what the rule is
 * for. The one number that CAN drift - what the suite costs today - is not here: the screen reads it
 * from the run log beside this block.
 *
 * Reads nothing, writes nothing: it is a record.
 */
final class SuiteOptimisation
{
    /** The day all of it was measured; every figure below is from that day's tree. */
    public const MEASURED = '2026-10-26';

    /**
     * The earliest line the run log holds, which is where this story starts: everything before it is
     * unmeasured, and the card says so rather than guessing. The suite has roughly DOUBLED in tests
     * since, which is why the seconds of then and of now are shown with their test counts beside them.
     */
    public const ORIGIN_DATE = '2026-10-12';

    public const ORIGIN_SECONDS = 152;

    public const ORIGIN_TESTS = 2694;

    public const TESTS_NOW = 4596;

    /**
     * What was done BEFORE the day of the four stages below. These are not part of that chain - they were
     * measured against other trees with other test counts - so they carry no seconds of their own here:
     * the card named in each holds its own figures.
     *
     * @return list<array{card: string, title: string, text: string}>
     */
    public static function earlier(): array
    {
        return [
            [
                'card' => 'P-201',
                'title' => 'Збірку вперше зміряли, а не оцінили',
                'text' => 'Доти «довго» було враженням. Картка зміряла, де прогін витрачає час, і перенесла тестовий сервер у памʼять: tmpfs замість диска, `innodb-flush-log-at-trx-commit=0`, без подвійного запису. Диск перестав диктувати ціну.',
            ],
            [
                'card' => 'P-245',
                'title' => 'Чотири процеси були зміряні на диску',
                'text' => 'Число процесів лишилось від заміру на диску — а машина вже була інша. Переміряли на базі в памʼяті й перейшли з чотирьох на шість. Саме це шість і простояло потім 187 повних збірок, поки його не переміряли знову.',
            ],
            [
                'card' => 'CLAUDE.md',
                'title' => 'Повна збірка перестала бути кроком кожної правки',
                'text' => 'Рішення власника 26.10: збірка ганялась ТРИЧІ на картку (агент, зведення, ворота) — 11–12 хвилин, із яких дві третини не додавали нічого. Лишились одні ворота перед пушем, а під час картки — тека картки плюс постійний набір. Це найбільший виграш дня, і він не в секундах прогону, а в тому, скільки разів його ганяти.',
            ],
        ];
    }

    /**
     * Each stage: what was wrong, what was done, what it cost before and after, and the card
     * that carries the measurement. `seconds` is the full suite through tools/verify.sh.
     *
     * @return list<array{card: string, title: string, problem: string, done: string, before: int, after: int, proof: string}>
     */
    public static function stages(): array
    {
        return [
            [
                'card' => 'P-496',
                'title' => 'Шість воркерів на машині з двадцятьма вісьмома ядрами',
                'problem' => 'Число 6 було успадковане від іншої машини, і більше за нього ніхто ніколи не пробував: у журналі прогонів 187 повних збірок, усі на шести.',
                'done' => 'Зміряно сітку 6/12/16/20 по три прогони. Коліно виявилось на 16.',
                'before' => 171,
                'after' => 107,
                'proof' => 'одинадцять дійсних точок, однаковий код, однакові 4 593 тести',
            ],
            [
                'card' => 'P-497',
                'title' => 'Кожен воркер переживав усю історію проєкту',
                'problem' => 'Стеля була не в ядрах. Одна `migrate:fresh` коштує 2,2 с; двадцять, запущених разом, — уже 24,8, бо воркери не працюють, а стоять у спільній черзі за DDL. Воркери стояли в спільній черзі за DDL, і на 20 воркерах 3 096 тестів із 3 631 ставали повільнішими, ніж на 6.',
                'done' => 'Підсумкова схема одним файлом: 87 CREATE замість 87 CREATE плюс 188 ALTER історії. Черга впала вдесятеро — до 2,5 с.',
                'before' => 107,
                'after' => 89,
                'proof' => 'схема з дампу тотожна схемі з міграцій, порожній діфф; усі 8 посіяних таблиць збігаються точним count(*)',
            ],
            [
                'card' => 'P-496',
                'title' => 'Стеля зсунулась, бо зникла причина, що її тримала',
                'problem' => 'Відповідь «16 воркерів» була правильна, поки кожен новий воркер додавав ще одну 23-секундну підготовку в чергу. Черги не стало — умов не стало.',
                'done' => 'Переміряно двома серіями: 93/94 на 16, 87/87 на 20, 82/83 на 24, 82 на 28. Замовчування стало 24.',
                'before' => 89,
                'after' => 82,
                'proof' => 'дві незалежні серії, ті самі 4 596 тестів',
            ],
            [
                'card' => 'P-499',
                'title' => 'Останні десять секунд причини не мають',
                'problem' => 'Тут стояло: «покинуті тестові бази коштують до третини часу» — бо та сама збірка дала 71 с на порожньому сховищі й 96 на забитому. Це була кореляція, яку я прочитав як причину.',
                'done' => 'Друга сесія зміряла три плеча власним баластом: порожнє, напівзаповнене й майже повне сховище, від 55 до 320 схем. Збірка не зрушилась: 72-74 с у всіх трьох. Отже бази ні до чого, а різниця із 82 с до 72 досі без названої причини.',
                'before' => 82,
                'after' => 72,
                'proof' => 'вісім повних прогонів по 4 634 тести, нуль падінь; сховище забите втричі щільніше, баз ушестеро більше — час той самий',
            ],
        ];
    }

    /** What the suite cost before any of it, in seconds of the full run. */
    public static function before(): int
    {
        return self::stages()[0]['before'];
    }

    /** What it cost after all of it. */
    public static function after(): int
    {
        return self::stages()[array_key_last(self::stages())]['after'];
    }

    /**
     * How many seconds shorter, NOT what share: DevelopmentStandingTest forbids this screen to put a
     * percent in its own voice (only a card's text may), so that the board never drifts into saying
     * "the project is N per cent done". An absolute figure is the sharper claim here anyway.
     */
    public static function saved(): int
    {
        return self::before() - self::after();
    }

    /**
     * The findings that were not what the work went looking for, and are worth more than the seconds.
     *
     * @return list<array{card: string, text: string}>
     */
    public static function byTheWay(): array
    {
        return [
            [
                'card' => 'P-497',
                'text' => 'Штатний `php artisan schema:dump` мовчки нищить кирилицю: штатна команда ніде не просить utf8mb4 і ще й знімає `SET NAMES` із файлу — далі клієнт у контейнері бере latin1. «Водійські права» ставали «????????? ?????» у DEFAULT колонки, «Заявка» — «Ð—Ð°ÑÐ²ÐºÐ°» в даних. Зелена збірка цього б не побачила.',
            ],
            [
                'card' => 'P-497',
                'text' => 'Та сама команда не несе посіву: сім міграцій сіють 17 рядків — налаштування магазину, статуси замовлень, ролі, замок нумерації, — а Laravel після дампу вважає ті міграції виконаними. Свіжа база вийшла б порожньою шкаралупою.',
            ],
            [
                'card' => 'P-500',
                'text' => 'Зелена збірка зелена тому, що роботу роздають цілими файлами. Варто роздати тести поодинці — і падають тести застави: є тест, який комітить `deposit_document_percent = 35` назавжди, бо DDL комітить і `RefreshDatabase` там свідомо не беруть. Таких файлів у збірці 78.',
            ],
            [
                'card' => 'P-498',
                'text' => 'Два важелі зміряно й ВІДХИЛЕНО: `--functional` не дає нічого (118-121 с проти 118 цілими файлами, дві сесії незалежно) — моє перше «вісім відсотків» виявилось розкидом трьох прогонів, а не різницею. `--order-by=duration` працював би проти нас — PHPUnit сортує за зростанням, тож найдовший файл пішов би останнім.',
            ],
        ];
    }
}
