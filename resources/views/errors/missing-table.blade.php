{{--
    P-209: what an admin screen says when the table under it does not exist, instead of a stack trace.
    Standalone on purpose: the panel layout may itself need the database. Inline styles only.
--}}
<!DOCTYPE html>
<html lang="uk">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Таблиці ще немає</title>
</head>
<body style="font-family: sans-serif; max-width: 48rem; margin: 3rem auto; padding: 0 1rem; line-height: 1.5;">
    <h1 style="font-size: 1.25rem;" data-missing-table="{{ $table }}">Цього екрана ще не можна відкрити: таблиці «{{ $table }}» немає.</h1>
    @if ($pending !== [])
        <p>Міграцію не накочено. Ненакочених: {{ count($pending) }}.</p>
        <ul>
            @foreach ($pending as $name)
                <li>{{ $name }}</li>
            @endforeach
        </ul>
        <p>Накочує їх людина, лише з --path (CLAUDE.md). Сторінка нічого не змінила.</p>
    @else
        <p>Серед ненакочених міграцій цієї таблиці немає, тож причина інша; подробиці в журналі.</p>
    @endif
    <p><a href="{{ url('/admin') }}">До адмінки</a></p>
</body>
</html>
