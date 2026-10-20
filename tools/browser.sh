#!/usr/bin/env bash
# P-395: the browser tests (tests/Browser, Laravel Dusk) - the things only an eye could check until now:
# does the narrow storefront slide sideways, is the first settings tab cut, does the other delivery
# block really disappear. Run by the owner, before or after a change to a stylesheet or a layout; NOT a
# step of tools/verify.sh (P-395 decided that: they are slower, and a red here is about pixels).
#
#   tools/browser.sh [phpunit args…]       # e.g. tools/browser.sh --filter ShopSettings
#
# Runs on the HOST (docker compose), like tools/verify.sh. What it does, in this order:
#   1. checks that `mariadb-test` (the in-memory test server) is running; it does NOT fall back to any other
#   2. raises the `chrome` service (compose profile `browser`; a plain `up` never starts it) if it is down
#   3. runs ONE one-off container: the application on 0.0.0.0:8000 (php -S, a SEPARATE process) and
#      phpunit.dusk.xml beside it. The container carries the network alias prokat.mandrivnyk.test - that is the
#      address the CHROME container uses (127.0.0.1 would be Chrome itself)
#   4. stops chrome again if THIS run raised it; says the exit code, the time and where the screenshots lie
#
# The database is written down, not inherited: .env.dusk.local says DB_HOST=mariadb-test and
# DB_DATABASE=mandrivnyk_app_test, DuskTestCase refuses to start on anything else, and the development
# database does not exist on that server. The application's .env is NEVER mounted; the only credentials that
# enter are the test server's own user and password, read from the running mariadb-test container and passed
# by name. BROWSER_DATABASE=<mandrivnyk_app_test…> picks another test database on purpose (a second session
# is running the build on the default one); anything outside that prefix is refused by DuskTestCase.
#
# A fresh git worktree has no vendor/ and no published assets (public/css/filament, public/css/app,
# public/js/filament are in .gitignore): missing ones are mounted from the main tree, as the test command does.
set -uo pipefail

cd "$(dirname "$0")/.."

started=$SECONDS
shots="storage/browser/screenshots"
runner="mandrivnyk-browser-run-$$"
raised=0

finish() {
  local code="$1"
  [[ $raised -eq 1 ]] && docker compose --profile browser rm -sf chrome >/dev/null 2>&1
  echo
  echo "== browser: exit $code, $((SECONDS - started)) s"
  echo "   screenshots: $PWD/$shots"
  [[ -d "$shots" ]] && ls -1 "$shots" 2>/dev/null | sed 's/^/     /'
  echo "   failures also leave console logs and page sources in $PWD/storage/browser/{console,source}"
  # The weakness of the measure, said on every run, green ones included (same habit as verify.sh).
  echo 'це лише три названі борги (вузька вітрина, смуга вкладок налаштувань, показ блоків доставки), а не «екран цілий»;'
  echo '  зелене тут не бачить жодного іншого екрана, іншого розміру вікна чи іншого браузера, окрім Chrome 155'
  exit "$code"
}
trap 'docker rm -f "$runner" >/dev/null 2>&1; finish 130' INT TERM

if ! docker compose ps --status running --services 2>/dev/null | grep -qx mariadb-test; then
  echo "!! browser: mariadb-test is not running. The browser tests go ONLY to it, never to the real server." >&2
  echo "   docker compose --profile test up -d --no-deps --wait mariadb-test" >&2
  exit 2
fi

db_user="$(docker compose exec -T mariadb-test printenv MARIADB_USER </dev/null)"
db_pass="$(docker compose exec -T mariadb-test printenv MARIADB_PASSWORD </dev/null)"
if [[ -z "$db_user" || -z "$db_pass" ]]; then
  echo "!! browser: could not read the test server's own user from the mariadb-test container" >&2
  exit 2
fi

if ! docker compose --profile browser ps --status running --services 2>/dev/null | grep -qx chrome; then
  raised=1
fi
if ! docker compose --profile browser up -d --no-deps --wait chrome >/dev/null; then
  echo "!! browser: the chrome service did not become healthy" >&2
  finish 2
fi

# Missing pieces of a fresh worktree come from the main tree.
main="$(dirname "$(git rev-parse --path-format=absolute --git-common-dir)")"
mounts=()
for path in vendor public/css/filament public/css/app public/js/filament; do
  # "missing" includes an empty directory: a bare `docker run -v` leaves one behind, owned by root
  if [[ -z "$(ls -A "$PWD/$path" 2>/dev/null)" && -e "$main/$path" ]]; then
    mounts+=(-v "$main/$path:/var/www/html/$path")
  fi
done

mkdir -p "$shots"
# only what THIS run left is listed at the end
rm -f "$shots"/*.png
extra_env=()
[[ -n "${BROWSER_DATABASE:-}" ]] && extra_env+=(-e "DB_DATABASE=$BROWSER_DATABASE")

DB_USERNAME="$db_user" DB_PASSWORD="$db_pass" docker run --rm --name "$runner" \
  --network mandrivnyk_default --network-alias prokat.mandrivnyk.test \
  -v "$PWD:/var/www/html" "${mounts[@]}" \
  --env-file .env.dusk.local -e DB_USERNAME -e DB_PASSWORD "${extra_env[@]}" \
  -e PHP_CLI_SERVER_WORKERS=4 -e PHP_MEMORY_LIMIT=1024M \
  -w /var/www/html mandrivnyk/php:8.4 sh -c '
    # the router (as `artisan serve` does) takes its public path from the working directory, so it starts in public/
    (cd public && exec php -S 0.0.0.0:8000 -t . ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php) >storage/browser/server.log 2>&1 &
    for i in $(seq 1 50); do php -r "exit(@fsockopen(\"127.0.0.1\", 8000) ? 0 : 1);" && break; sleep 0.2; done
    vendor/bin/phpunit -c phpunit.dusk.xml "$@"
  ' sh "$@"
code=$?

finish "$code"
