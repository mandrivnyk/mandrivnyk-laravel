#!/usr/bin/env bash
# P-401: the screen tour - NOT a test and NOT a step of tools/browser.sh, tools/verify.sh or the build.
# It opens every screen on its list in a real Chrome, saves a picture of each and writes down what it could
# not open and why. It asserts nothing and cannot fail because of the storefront or the admin; its only
# consumer is a person who then looks. Run by hand:
#
#   tools/screen-tour.sh
#
# Pictures and the description (INDEX.md: screen -> file -> address -> width) go to storage/browser/tour/
# (/storage/browser is in .gitignore). Same machinery and same guards as tools/browser.sh (P-395): the
# one-off container with the application on :8000 and the alias prokat.mandrivnyk.test, the in-memory
# `mariadb-test` server only, DuskTestCase refusing to start on any other host or database. The development
# database is not reachable from here: it is on another server and the application's .env is never mounted.
# BROWSER_DATABASE=<mandrivnyk_app_test…> picks another test database, as for browser.sh.
set -uo pipefail

cd "$(dirname "$0")/.."

started=$SECONDS
out="storage/browser/tour"
runner="mandrivnyk-tour-run-$$"
raised=0

finish() {
  local code="$1"
  [[ $raised -eq 1 ]] && docker compose --profile browser rm -sf chrome >/dev/null 2>&1
  echo
  echo "== screen tour: exit $code, $((SECONDS - started)) s"
  echo "   pictures and INDEX.md: $PWD/$out"
  echo '   це розвідка, а не перевірка: обхід нічого не стверджує, знімок — один браузер (Chrome 155), одна ширина, один стан даних'
  exit "$code"
}
trap 'docker rm -f "$runner" >/dev/null 2>&1; finish 130' INT TERM

if ! docker compose ps --status running --services 2>/dev/null | grep -qx mariadb-test; then
  echo "!! screen tour: mariadb-test is not running. The tour goes ONLY to it, never to the real server." >&2
  echo "   docker compose --profile test up -d --no-deps --wait mariadb-test" >&2
  exit 2
fi

test_container="$(docker compose ps -q mariadb-test)"
db_user="$(docker exec "$test_container" printenv MARIADB_USER </dev/null)"
db_pass="$(docker exec "$test_container" printenv MARIADB_PASSWORD </dev/null)"
if [[ -z "$db_user" || -z "$db_pass" ]]; then
  echo "!! screen tour: could not read the test server's own user from the mariadb-test container" >&2
  exit 2
fi

if ! docker compose --profile browser ps --status running --services 2>/dev/null | grep -qx chrome; then
  raised=1
fi
if ! docker compose --profile browser up -d --no-deps --wait chrome >/dev/null; then
  echo "!! screen tour: the chrome service did not become healthy" >&2
  finish 2
fi

# Missing pieces of a fresh worktree come from the main tree (as in browser.sh).
main="$(dirname "$(git rev-parse --path-format=absolute --git-common-dir)")"
mounts=()
for path in vendor public/css/filament public/css/app public/js/filament; do
  if [[ -z "$(ls -A "$PWD/$path" 2>/dev/null)" && -e "$main/$path" ]]; then
    mounts+=(-v "$main/$path:/var/www/html/$path")
  fi
done

mkdir -p "$out"
# only what THIS run left is described
rm -f "$out"/*.png "$out"/INDEX.md
extra_env=()
[[ -n "${BROWSER_DATABASE:-}" ]] && extra_env+=(-e "DB_DATABASE=$BROWSER_DATABASE")

DB_USERNAME="$db_user" DB_PASSWORD="$db_pass" docker run --rm --name "$runner" \
  --network mandrivnyk_default --network-alias prokat.mandrivnyk.test \
  -v "$PWD:/var/www/html" "${mounts[@]}" \
  --env-file .env.dusk.local -e DB_USERNAME -e DB_PASSWORD "${extra_env[@]}" \
  -e PHP_CLI_SERVER_WORKERS=4 -e PHP_MEMORY_LIMIT=1024M \
  -w /var/www/html mandrivnyk/php:8.4 sh -c '
    (cd public && exec php -S 0.0.0.0:8000 -t . ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php) >storage/browser/server.log 2>&1 &
    for i in $(seq 1 50); do php -r "exit(@fsockopen(\"127.0.0.1\", 8000) ? 0 : 1);" && break; sleep 0.2; done
    vendor/bin/phpunit -c phpunit.tour.xml "$@"
  ' sh "$@"
code=$?

finish "$code"
