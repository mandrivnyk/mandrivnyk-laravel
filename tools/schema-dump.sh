#!/usr/bin/env bash
# P-497: the schema of the test database as ONE file, so a worker creates 87 tables instead of
# living through 275 operations of history. Runs on the HOST, like tools/verify.sh.
#
#   tools/schema-dump.sh [prefix]     # default mandrivnyk_app_test_schema
#
# WHY THIS EXISTS INSTEAD OF `php artisan schema:dump`, and it is not a preference:
# Laravel builds its dump command in MySqlSchemaState::connectionString(), which carries NO
# character set, and adds `--skip-set-charset`, which strips `SET NAMES` from the file. In this
# container the client then falls back to latin1 and EVERY Ukrainian string in the schema is
# destroyed - measured 2026-10-26:
#     column default   Водійські права  ->  ????????? ?????   (question marks, unrecoverable)
#     seeded row       Заявка           ->  Ð—Ð°ÑÐ²ÐºÐ°          (utf-8 read as latin1)
# So this asks for utf8mb4 explicitly AND keeps `SET NAMES` in the file, which makes the file
# self-describing: whatever charset the loading client defaults to, the file states its own.
#
# It also carries DATA, which `schema:dump` does not: seven migrations seed seventeen rows, and
# without them a fresh database has no shop settings, no order statuses, no roles and no
# order-number lock. tests/Feature/Docs/SchemaDumpTest.php is the guard that says so out loud.
set -euo pipefail
cd "$(dirname "$0")/.."

prefix="${1:-mandrivnyk_app_test_schema}"
out="database/schema/mariadb-schema.sql"
# the tables seven migrations seed; the `migrations` table itself is what tells Laravel what is done
SEEDED="board_marks order_number_lock roles role_powers rental_shop_setting_translations order_status_labels rental_shop_settings"

echo "== a database built by the migrations themselves: $prefix"
docker compose exec -T -e "DB_DATABASE=$prefix" -e DB_HOST=mariadb-test app \
  php artisan migrate:fresh --force -q --schema-path=/dev/null

echo "== dumping schema + the rows that are seeded, in utf8mb4"
docker compose exec -T mariadb-test sh -c \
  "mariadb-dump -uroot -p\$MARIADB_ROOT_PASSWORD --default-character-set=utf8mb4 \
     --no-tablespaces --skip-add-locks --skip-comments --tz-utc --no-data $prefix" > "$out"

docker compose exec -T mariadb-test sh -c \
  "mariadb-dump -uroot -p\$MARIADB_ROOT_PASSWORD --default-character-set=utf8mb4 \
     --no-tablespaces --skip-add-locks --skip-comments --no-create-info --complete-insert \
     $prefix migrations $SEEDED" >> "$out"

echo "== what came out"
printf '   tables  %s\n' "$(grep -c '^CREATE TABLE' "$out")"
printf '   inserts %s\n' "$(grep -c '^INSERT INTO' "$out")"
printf '   SET NAMES present: %s\n' "$(grep -c 'SET NAMES' "$out")"
printf '   bytes   %s\n' "$(wc -c < "$out")"
if grep -q '?????' "$out"; then
  echo "   REFUSED: the dump carries question marks where Ukrainian text should be" >&2
  exit 1
fi
