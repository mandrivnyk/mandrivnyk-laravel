{{--
    docs/tasks/P-147-how-rental-works.md. Text only: nothing here posts or reads the business.
    The rule of the page is "only what the screens have today", and a button named below was
    looked up in the code. No Tailwind utilities (the panel does not load them) and no comments
    inside HTML attributes; the classes are `adm-how-*` from resources/css/filament/how-rental-works.css.
--}}
@php
    use App\Modules\Rental\Filament\Pages\HowRentalWorks as P;
@endphp

<x-filament-panels::page>
    <div class="adm-how">
        <div class="adm-how-notice" data-how-notice>
            Ця сторінка описує задум і екрани, а не досвід: на 2026-10-08 жодне бронювання ще не проходило
            шляху видачі в новій системі. Чого ще немає на екранах, сказано в останньому розділі.
        </div>

        <h2 class="adm-how-title" id="two-things" data-how-section="two-things">{{ P::SECTIONS['two-things'] }}</h2>
        <p><strong>Модель</strong> — це товар у каталозі: «Прокат трьохмісного намету Terra Incognita Alfa 3+1». Клієнт бронює <strong>модель</strong>.</p>
        <p><strong>Одиниця</strong> — конкретна фізична річ із інвентарним номером: <code>Alfa 3 №7</code>. Її видають з рук.</p>
        <p>Модель буває двох видів, і це вибір на картці товару:</p>
        <table class="adm-how-table">
            <thead>
                <tr><th>вид</th><th>коли</th><th>де кількість</th></tr>
            </thead>
            <tbody>
                <tr><td><strong>поштучний облік</strong></td><td>речі різняться: стан, розмір, комплект</td><td>у «Парку одиниць», кожна окремим рядком</td></tr>
                <tr><td><strong>числом</strong></td><td>речі однакові й знеособлені</td><td>поле «Скільки є, од.» на картці товару</td></tr>
            </tbody>
        </table>
        <p>Одне з двох, ніколи обидва. Модель із увімкненим поштучним обліком поля кількості не має.</p>

        <h2 class="adm-how-title" id="new-product" data-how-section="new-product">{{ P::SECTIONS['new-product'] }}</h2>
        <ol>
            <li><strong>Товари → Створити.</strong></li>
            <li>Назва <strong>двома мовами</strong> — вкладки «Українська» й «Русский»; українська обовʼязкова для запуску.</li>
            <li>Адреса (поле «Slug»), «Категорія», «Здається в прокат».</li>
            <li><strong>Збережіть</strong> — і лише тоді в картці зʼявиться блок «Варіанти».</li>
            <li><strong>Варіант</strong> із ціною (кнопка «Додати варіант»). Без варіанта товар не має ні ціни, ні артикула.</li>
            <li>Тариф: розділи «Тариф» і «Сходинки тарифу» — драбинка «днів → ціна».</li>
            <li>«Опублікований на сайті» — коли товар має бути на вітрині.</li>
        </ol>

        <h2 class="adm-how-title" id="new-fleet" data-how-section="new-fleet">{{ P::SECTIONS['new-fleet'] }}</h2>
        <p><strong>Якщо модель ведеться поштучно:</strong></p>
        <ol>
            <li>Картка товару → увімкнути «Стежимо за кожною річчю окремо», зберегти.</li>
            <li><strong>Парк одиниць → Створити</strong>, по одному рядку на річ: інвентарний номер, розмір, розташування.</li>
            <li>Дату придбання ставити, <strong>лише якщо вона відома</strong>. Порожнє означає «невідомо», і це краще за вигадану дату.</li>
        </ol>
        <p><strong>Якщо числом:</strong> картка товару → «Скільки є, од.». Порожнє — «невідомо», нуль — «жодної».</p>

        <h2 class="adm-how-title" id="phone-call" data-how-section="phone-call">{{ P::SECTIONS['phone-call'] }}</h2>
        <ol>
            <li><strong>Замовлення → Створити.</strong></li>
            <li>Клієнт: «Наявний» — знайти за телефоном або імʼям; «Новий» — завести нового.</li>
            <li>Рядки («Додати позицію»): товар, дати видачі й повернення, кількість.</li>
            <li><strong>Накладки показують, але не блокують.</strong> Якщо на ці дати вже є броні, система перелічить їх під рядком (дати, кількість, номер замовлення, статус) — а рішення ваше: у прокаті буває і «віддам раніше», і «клієнт не прийде».</li>
            <li>
                Статус веде драбинка. Назви на екрані — з налаштувань статусів, зараз це
                «Підтверджено по телефону» (усна бронь) → «Оплачена бронь» → «Видано» → «Здано».
                Нове замовлення стартує зі статусу, який ви оберете в блоці «Статус»; далі на картці замовлення
                у блоці «Перевести в стан» — кнопка з назвою потрібного статусу (з будь-якого в будь-який).
            </li>
        </ol>
        <p><strong>Бронь ставиться на модель, а не на конкретну річ.</strong> Конкретну дає менеджер при видачі — так менше перекладань, коли щось повернули пізніше. Якщо треба відкласти саме цю річ — «Видача й повернення → <strong>Закріпити річ</strong>».</p>

        <h2 class="adm-how-title" id="issue" data-how-section="issue">{{ P::SECTIONS['issue'] }}</h2>
        <ol>
            <li><strong>Видача й повернення</strong>, знайти бронь (список за замовчуванням показує лише видані — змініть фільтр «Статус»).</li>
            <li><strong>Видати</strong> → обрати вільну одиницю.</li>
            <li>Якщо потрібної вільної немає — є <strong>«Наполягти»</strong>: видати не готову або ще зайняту річ, <strong>назвавши причину</strong>. Причина лишається в журналі.</li>
            <li>Застава — поки що <strong>руками, поза системою</strong> (див. розділ «Чого ще немає»).</li>
        </ol>

        <h2 class="adm-how-title" id="receive" data-how-section="receive">{{ P::SECTIONS['receive'] }}</h2>
        <ol>
            <li><strong>Видача й повернення → Прийняти назад.</strong></li>
            <li>
                Потім <strong>Парк одиниць → Оглянути</strong> ту річ і поставити, у якому вона стані:
                @foreach (P::inspectionResults() as $code => $word)
                    <span data-unit-status="{{ $code }}">{{ $word }} (<code>{{ $code }}</code>)</span>@if (! $loop->last), @else. @endif
                @endforeach
                Екран огляду називає стани тими самими словами; у дужках код, під яким стан лежить у базі.
            </li>
            <li>Поки річ не «готова», вона <strong>не пропонується</strong> до видачі.</li>
        </ol>

        <h2 class="adm-how-title" id="not-yet" data-how-section="not-yet">{{ P::SECTIONS['not-yet'] }}</h2>
        <ul>
            <li><strong>Екрана застав</strong> — таблиця є, екрана немає; застава ведеться поза системою.</li>
            <li><strong>Перенесені замовлення не редагуються</strong>: 1707 замовлень із легасі (виміряно 2026-10-08) лишаються копією, бо старий сайт до перемикання головний. Виправляти — у старій адмінці.</li>
            <li><strong>Майбутні броні з таблиці Google</strong> ще не перенесено.</li>
            <li>Жодна бронь ще не пройшла видачі в новій системі: <code>occupancies</code> порожня.</li>
        </ul>
    </div>
</x-filament-panels::page>
