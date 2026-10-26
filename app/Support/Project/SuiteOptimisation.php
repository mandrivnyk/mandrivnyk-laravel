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
                'problem' => 'Стеля була не в ядрах: 20 одночасних migrate:fresh коштували 24,8 с проти 2,2 с для однієї. Воркери стояли в спільній черзі за DDL, і на 20 воркерах 85 % усіх тестів ставали повільнішими, ніж на 6.',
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
                'title' => 'Покинуті бази, яких ніхто не рахував',
                'problem' => 'Невдалий прогін лишає свої бази навмисно (P-253: саме в них треба дивитись), і за день їх набігає сотня з гаком. На 168 базах сховище було забите на 55 %, і та сама збірка коштувала 96 секунд замість 71.',
                'done' => 'Поки прибирання робиться рукою; картка вимагає спершу розрізнити причину — тіснота сховища чи словник даних — і лише тоді ставити межу.',
                'before' => 82,
                'after' => 72,
                'proof' => 'три прогони на 11 % сховища проти трьох на 55 %',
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

    public static function savedPercent(): int
    {
        return (int) round((self::before() - self::after()) * 100 / self::before());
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
                'text' => 'Штатний `php artisan schema:dump` мовчки нищить кирилицю: команда Laravel не несе кодування й додає `--skip-set-charset`, тож клієнт падає на latin1. «Водійські права» ставали «????????? ?????» у DEFAULT колонки, «Заявка» — «Ð—Ð°ÑÐ²ÐºÐ°» в даних. Зелена збірка цього б не побачила.',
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
                'text' => 'Два важелі зміряно й ВІДХИЛЕНО: `--functional` дає 8 %, але червоніє, а пакетування, що повертає зелений колір, з’їдає весь виграш. `--order-by=duration` працював би проти нас — PHPUnit сортує за зростанням, тож найдовший файл пішов би останнім.',
            ],
        ];
    }
}
