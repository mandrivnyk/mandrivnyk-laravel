# Mandrivnyk — Laravel

Повні інструкції — у [CLAUDE.md](CLAUDE.md), аналіз і рішення — у `docs/`.

Найважливіше:

- Усе запускається через Docker: `docker compose exec app php artisan ...`. PHP, Composer і Node на хості немає — не встановлюй їх.
- `../legacy` і `../legacy-data` — тільки читання; легасі-БД доступна лише користувачем `legacy_ro`.
- Не чіпай інші Docker-проєкти на сервері; жодних `docker system prune`, `docker container prune`, `docker volume prune`.
- Секрети з `.env` не читати й не друкувати.
- Логіку прокату портувати 1:1, спершу тести.
