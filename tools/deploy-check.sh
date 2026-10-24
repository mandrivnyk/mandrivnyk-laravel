#!/usr/bin/env bash
# P-437: the check of a deployment, before the first start and after every update (docs/deployment.md).
#
#   tools/deploy-check.sh env     # BEFORE `docker compose up`: is the .env filled and sane (host only, no docker)
#   tools/deploy-check.sh stack   # AFTER the steps: is everything up, migrated, published, writable, answering
#   tools/deploy-check.sh         # both
#
# Runs on the HOST of the server, in the repository root. It is a CHECK, not a deployment: it changes
# nothing and sends nothing (mail:check opens a session with the SMTP server and closes it).
# It prints NAMES and verdicts, never a value of the .env: a green or red line is safe to paste into a chat.
# Exit code 0 only when there is no FAIL. A `warn` is a state of the setup (a feature that is off), not a failure.
#
# Environment (all optional):
#   DEPLOY_CHECK_URL   where the app listens on this machine, default http://127.0.0.1:8080
#   DEPLOY_CHECK_COMPOSE   extra arguments for EVERY `docker compose` call, e.g. "-p probe437 -f compose.yaml -f ../override.yaml".
#                      On the server nothing is set. A rehearsal MUST set it: compose.yaml starts with `name: mandrivnyk`,
#                      so without `-p` every call lands on the project of that name - on the developer machine, the live one.
set -uo pipefail

cd "$(dirname "$0")/.."

stage="${1:-all}"
url="${DEPLOY_CHECK_URL:-http://127.0.0.1:8080}"
fails=0

ok()   { printf '  ok    %s\n' "$1"; }
bad()  { printf '  FAIL  %s\n' "$1"; fails=$((fails + 1)); }
warn() { printf '  warn  %s\n' "$1"; }

# The LAST uncommented `KEY=value` of .env, quotes stripped. Not `source`: a value may hold a $ or a space.
val() {
    local line
    line="$(grep -E "^$1=" .env 2>/dev/null | tail -n1)" || true
    line="${line#*=}"
    line="${line%\"}"; line="${line#\"}"
    printf '%s' "$line"
}

need() { # need KEY - must be non-empty
    if [ -z "$(val "$1")" ]; then bad "$1 is empty - the owner fills it (docs/deployment.md, section 3)"; else ok "$1 is set"; fi
}

check_env() {
    echo "== .env"
    if [ ! -f .env ]; then
        bad ".env does not exist: cp .env.production.example .env"
        return
    fi
    for k in DB_DATABASE DB_USERNAME DB_PASSWORD DB_ROOT_PASSWORD SITE_PROKAT_HOST APP_URL \
             MAIL_HOST MAIL_PORT MAIL_USERNAME MAIL_PASSWORD MAIL_FROM_ADDRESS; do
        need "$k"
    done
    [ "$(val APP_ENV)" = "production" ] && ok "APP_ENV=production" \
        || bad "APP_ENV is not production (the dev login and the debug pages are tied to it)"
    [ "$(val APP_DEBUG)" = "false" ] && ok "APP_DEBUG=false" \
        || bad "APP_DEBUG is not false (an error page would print the code and the environment)"
    [ "$(val DB_HOST)" = "mariadb" ] && ok "DB_HOST=mariadb" \
        || bad "DB_HOST is not the compose service name mariadb"
    case "$(val MAIL_MAILER)" in
        smtp) ok "MAIL_MAILER=smtp" ;;
        *) bad "MAIL_MAILER is not smtp (log/array write the letter down and send nothing)" ;;
    esac
    case "$(val SITE_PROKAT_HOST)" in
        *://*|*/*) bad "SITE_PROKAT_HOST must be a bare domain, without scheme or path" ;;
        *.test) bad "SITE_PROKAT_HOST is the dev domain" ;;
    esac
    app_host="$(val APP_URL)"; app_host="${app_host#*://}"; app_host="${app_host%%[/:]*}"
    if [ -n "$app_host" ] && [ -n "$(val SITE_PROKAT_HOST)" ]; then
        [ "$app_host" = "$(val SITE_PROKAT_HOST)" ] && ok "APP_URL and SITE_PROKAT_HOST name the same domain" \
            || bad "APP_URL names a different domain than SITE_PROKAT_HOST (the links in letters would lead elsewhere than the site answers)"
    fi
    case "$(val APP_URL)" in
        https://*) ok "APP_URL is https" ;;
        '') ;;
        *) warn "APP_URL is not https: links in letters will be http; fine only until TLS stands (docs/deployment.md, section 8)" ;;
    esac
    # P-442: whose X-Forwarded-Proto the app believes. The check sees the .env, not the proxy: it cannot tell that the
    # address listed is the one the app container sees the proxy under - that is proved by the first request through TLS.
    proxies="$(val TRUSTED_PROXIES)"
    case "$proxies" in
        *'*'*) bad "TRUSTED_PROXIES holds a wildcard: any caller could then print https or its own client address into a signed link" ;;
        '') case "$(val APP_URL)" in
                https://*) bad "APP_URL is https but TRUSTED_PROXIES is empty: the app would print http:// into canonical links and signed links of letters (docs/deployment.md, section 8)" ;;
                *) warn "TRUSTED_PROXIES is empty: fine until a TLS proxy stands; name it before (docs/deployment.md, section 8)" ;;
            esac ;;
        *) ok "TRUSTED_PROXIES names $(printf '%s' "$proxies" | tr ',' '\n' | grep -c .) address(es)" ;;
    esac
    # P-442, measured 24.10: the `secure` flag is put on the session cookie BY ITSELF once the application sees
    # https (Symfony Response::prepare sets it on every cookie whose own value is null, and SESSION_SECURE_COOKIE
    # unset means null). So this is not about making the flag appear - it is about not losing it in silence: the
    # automatic flag rides on TRUSTED_PROXIES naming the right address, and the variable does not.
    case "$(val APP_URL)/$(val SESSION_SECURE_COOKIE)" in
        https://*/true) ok "SESSION_SECURE_COOKIE=true (the cookie stays secure even if the proxy list is wrong)" ;;
        https://*) warn "SESSION_SECURE_COOKIE is not true: the secure flag then hangs on TRUSTED_PROXIES being right, and a wrong list hands the session cookie out without it, silently (docs/deployment.md, section 8)" ;;
        */true) bad "SESSION_SECURE_COOKIE=true while APP_URL is not https: the browser will not send that cookie back over http and the sign-in will not work" ;;
    esac
    [ -n "$(val NOVA_POSHTA_API_KEY)" ] && ok "NOVA_POSHTA_API_KEY is set" \
        || warn "NOVA_POSHTA_API_KEY is empty: the checkout asks for the branch as plain text, the night load does not run"
    if [ -n "$(val TELEGRAM_BOT_TOKEN)" ] && [ -n "$(val TELEGRAM_CHAT_ID)" ]; then ok "Telegram token and chat are set"
    else warn "TELEGRAM_BOT_TOKEN / TELEGRAM_CHAT_ID not both set: the manager gets no notice of a new request"; fi
}

dc() { docker compose ${DEPLOY_CHECK_COMPOSE:-} "$@"; }

http() { # http PATH [HOST] -> status code
    curl -s -o /dev/null -m 20 -w '%{http_code}' ${2:+-H "Host: $2"} "$url$1" 2>/dev/null || true
}

check_stack() {
    echo "== services"
    local svc state
    for svc in mariadb redis app queue scheduler; do
        state="$(dc ps --format '{{.State}} {{.Health}}' "$svc" 2>/dev/null | head -n1)"
        case "$state" in
            "running healthy"|"running ") ok "$svc: ${state% }" ;;
            *) bad "$svc: '${state:-not created}' (expected running, healthy where it has a check)" ;;
        esac
    done

    echo "== code and published files"
    [ -f vendor/autoload.php ] && ok "vendor/ is installed" || bad "vendor/ is missing: composer install (step 4)"
    case "$(val APP_KEY)" in base64:?*) ok "APP_KEY is set" ;; *) bad "APP_KEY is empty: php artisan key:generate (step 5)" ;; esac
    [ -f public/css/filament/filament/app.css ] && ok "Filament assets are published" \
        || bad "Filament assets are not published: php artisan filament:assets"
    [ -f public/css/app/admin-base.css ] && ok "admin styles are published" \
        || bad "admin styles are not published: php artisan filament:assets"
    [ -L public/storage ] && ok "public/storage link exists" || bad "public/storage link is missing: php artisan storage:link"

    echo "== rights and database"
    if dc exec -T app sh -c 'test -w storage/logs && test -w storage/framework/views && test -w bootstrap/cache && test -z "$(find storage bootstrap/cache ! -user www-data | head -n1)"' </dev/null 2>/dev/null; then
        ok "storage/ and bootstrap/cache are writable and owned by the app user"
    else
        bad "storage/ or bootstrap/cache is not writable or has a file of another owner (the admin answers 500): chown -R 1000:1000 storage bootstrap/cache"
    fi
    pending="$(dc exec -T app php artisan migrate:status </dev/null 2>/dev/null | grep -c 'Pending' || true)"
    if dc exec -T app php artisan migrate:status </dev/null >/dev/null 2>&1; then
        [ "${pending:-0}" = "0" ] && ok "no pending migrations" || bad "${pending} pending migrations: php artisan migrate --force"
    else
        bad "migrate:status failed: no database connection or the migrations table is missing"
    fi

    echo "== processes"
    dc exec -T queue sh -c 'ps ax | grep -q "[q]ueue:work"' </dev/null 2>/dev/null && ok "queue worker is a running process" \
        || bad "no queue:work process in the queue container"
    dc exec -T scheduler sh -c 'ps ax | grep -q "[s]chedule:work"' </dev/null 2>/dev/null && ok "scheduler is a running process" \
        || bad "no schedule:work process in the scheduler container"

    echo "== HTTP ($url)"
    local host code
    host="$(val SITE_PROKAT_HOST)"
    code="$(http /up)"; [ "$code" = "200" ] && ok "/up -> 200 (alive; says nothing about the database)" || bad "/up -> ${code:-no answer}"
    # NOT `/`: the Laravel welcome page answers 200 on ANY host (measured in the rehearsal: with a wrong
    # SITE_PROKAT_HOST `/` was 200 and `/ru/` 404). The request below carries the host FROM .env, so this proves the
    # app answers to the host it is told to; it cannot know that this is the domain visitors come with - the env stage
    # compares it with APP_URL, and the rest is the owner's look at the real address (docs/deployment.md, section 10).
    code="$(http /ru/ "$host")"; [ "$code" = "200" ] && ok "/ru/ on the shop host -> 200 (the storefront, not the welcome page)" \
        || bad "/ru/ on the shop host -> ${code:-no answer} (404 = SITE_PROKAT_HOST differs from the domain the request came with)"
    code="$(http /sitemap.xml "$host")"; [ "$code" = "200" ] && ok "/sitemap.xml -> 200" || bad "/sitemap.xml -> ${code:-no answer}"
    code="$(http /admin/login "$host")"; [ "$code" = "200" ] && ok "/admin/login -> 200" || bad "/admin/login -> ${code:-no answer}"
    code="$(http /dev-login "$host")"; [ "$code" = "404" ] && ok "/dev-login does not exist" || bad "/dev-login -> ${code:-no answer} (expected 404: the passwordless way in must not exist here)"

    echo "== mail"
    if dc exec -T app php artisan mail:check </dev/null >/dev/null 2>&1; then ok "mail:check: the SMTP server answered and took the login"
    else bad "mail:check failed - run it by hand to read why: docker compose exec app php artisan mail:check"; fi

    check_backups
}

# P-444: a backup that quietly stopped looks exactly like one that is working, and `tools/backup.sh status` was
# visible only to whoever thought to run it. It prints its own `ok`/`FAIL` lines - how old the newest copy is, and
# whether the last run carried it off the machine - so they are passed through as they come and its exit code decides.
# A stage of its own as well as part of `stack`, because "are the copies still happening" is a question worth asking
# on its own. DEPLOY_CHECK_BACKUP points it at a stub instead of the real copies, which is how it is tested.
check_backups() {
    echo "== backups"
    local out
    if out="$(${DEPLOY_CHECK_BACKUP:-tools/backup.sh status} 2>&1)"; then
        printf '%s\n' "$out" | sed 's/^/  /'
    else
        printf '%s\n' "$out" | sed 's/^/  /'
        bad "backups: the lines above are from tools/backup.sh status (docs/backups.md)"
    fi
}

case "$stage" in
    env) check_env ;;
    stack) check_stack ;;
    backups) check_backups ;;
    all) check_env; check_stack ;;
    *) echo "usage: tools/deploy-check.sh [env|stack|backups]" >&2; exit 2 ;;
esac

echo
if [ "$fails" -eq 0 ]; then echo "deploy-check: no FAIL"; else echo "deploy-check: $fails FAIL"; fi
echo "Not checked here, and cannot be from inside the machine: TLS and the firewall from outside, the DNS, where the letter lands"
echo "(inbox or spam), backups. They are named in docs/deployment.md, section 10."
[ "$fails" -eq 0 ]
