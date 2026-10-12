#!/usr/bin/env bash
# P-202: a parallel test run under its own prefix, with the databases made first.
#
#   tools/test-parallel.sh <prefix> [artisan test args…]
#   tools/test-parallel.sh <prefix> --check        # verify only, create nothing
#
# Runs on the HOST (docker compose). Step 1 creates `<prefix>` and
# `<prefix>_test_1…N` one after another and opens each (tools/test-databases.php);
# if any cannot be opened the run does NOT start and the name is printed.
# Step 2 is `artisan test --parallel --processes=N`; N is TEST_PROCESSES
# (default 6, P-245: measured on the in-memory base) and is passed to BOTH steps, so the databases made are
# the databases the workers use. Do not put --processes in the artisan args. The run has a ceiling, TEST_RUN_TIMEOUT seconds (default 1200):
# past it the run is killed with a named message instead of hanging for hours.
#
# P-201: the tests run against the in-memory instance `mariadb-test` (compose
# profile `test`), not against the real `mariadb`: 289 s -> see CLAUDE.md. If it
# is not running the script says so and stops; it does NOT fall back silently.
# TEST_DB_HOST=mariadb points a run at the real server on purpose.
#
# This does not check that the container is quiet — that stays a separate command.
set -uo pipefail

prefix="${1:-}"
if [[ -z "$prefix" || "$prefix" == --* ]]; then
  echo "usage: $0 <prefix, e.g. mandrivnyk_app_test_p202> [--check | artisan test args…]" >&2
  exit 2
fi
shift

cd "$(dirname "$0")/.."

procs="${TEST_PROCESSES:-6}"
if ! [[ "$procs" =~ ^[1-9][0-9]*$ ]]; then
  echo "[test-parallel] TEST_PROCESSES must be a positive integer, got '$procs'" >&2
  exit 2
fi

host="${TEST_DB_HOST:-mariadb-test}"
if [[ "$host" == "mariadb-test" ]] && ! docker compose ps --format '{{.Service}} {{.State}}' | grep -q '^mariadb-test running'; then
  echo "[test-parallel] the in-memory test database is not running. Start it: docker compose --profile test up -d --no-deps --wait mariadb-test  (or TEST_DB_HOST=mariadb for the real server)" >&2
  exit 1
fi

if [[ "${1:-}" == "--check" ]]; then
  exec docker compose exec -T -e "DB_DATABASE=$prefix" -e "DB_HOST=$host" app php tools/test-databases.php --check "$procs" </dev/null
fi

docker compose exec -T -e "DB_DATABASE=$prefix" -e "DB_HOST=$host" app php tools/test-databases.php "$procs" </dev/null || {
  echo "[test-parallel] databases are not ready — the run was NOT started." >&2
  exit 1
}

limit="${TEST_RUN_TIMEOUT:-1200}"
docker compose exec -T -e "DB_DATABASE=$prefix" -e "DB_HOST=$host" app timeout "$limit" php artisan test --parallel --processes="$procs" "$@" </dev/null
code=$?
if [[ $code -eq 124 ]]; then
  echo "[test-parallel] KILLED after ${limit}s: the run hung. Stop the processes, list the databases of '$prefix', run again with the same prefix (CLAUDE.md)." >&2
fi
exit $code
