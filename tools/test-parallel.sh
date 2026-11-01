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
# (default 24, P-498: 16 was right while the DDL queue existed; P-497 removed it and the knee moved -
# 93/94 s at 16, 87/87 at 20, 82/83 at 24, 82 at 28, two series. P-496: 171 s at 6, 115 at 12, 107 at 16, 106 at 20 - three runs each, same code, same 4593
# tests. The ceiling is NOT the cores (28 of them) but the DDL queue of the one test server: 20 concurrent
# migrate:fresh take 24.8 s against 2.2 s for one, and at 20 workers 85 per cent of the tests are slower
# than at 6. P-245's 6 was inherited from another machine) and is passed to BOTH steps, so the databases made are
# the databases the workers use. Do not put --processes in the artisan args. The run has a ceiling, TEST_RUN_TIMEOUT seconds (default 1200):
# past it the run is killed with a named message instead of hanging for hours.
#
# P-457: the prefix now separates the FILES as well. Under `APP_ENV=testing` bootstrap/app.php moves
# storage_path() to storage/framework/testing/runs/<prefix>, because Storage::fake() cleans
# <storage>/framework/testing/disks/<disk>_test_<worker> at every call and the worker numbers repeat in
# every run - two runs at once used to wipe each other's files mid-test. Nothing to pass: the prefix this
# script already exports as DB_DATABASE is the key.
#
# P-201: the tests run against the in-memory instance `mariadb-test` (compose
# profile `test`), not against the real `mariadb`: 289 s -> see CLAUDE.md. If it
# is not running the script says so and stops; it does NOT fall back silently.
# TEST_DB_HOST=mariadb points a run at the real server on purpose.
# P-565: tools/test-databases.php refuses to CREATE a test database on the real server unless told it is on
# purpose; this wrapper tells it exactly when TEST_DB_HOST=mariadb was set (that IS the deliberate act), so the
# documented path works as before, while `-e DB_DATABASE=… ` without a host no longer lays a base there.
#
# P-244: every run leaves ONE line about itself, so "what is it doing and how fast"
# is one `tail`, not a guess from `ps ax` (which does not show the environment, and
# the command line is the same on the cheap path and the dear one):
#
#   tail -n 5 "${TEST_RUN_LOG:-$HOME/.local/state/mandrivnyk/test-runs.log}"
#
# Tab-separated: finished-at (ISO, local), prefix, host, processes, tests, assertions,
# failed, seconds, exit code, outcome (ok | failed | killed | no-databases | refused),
# and (P-511) the NAMES of the tests that fell.
# Tests/assertions/failed are read from the artisan summary; `-` when there was none
# (killed, databases not ready, --check).
#
# P-511: the eleventh field is appended, never inserted. `docs:day` and tools/task-dates.sh
# read the first ten by number, so a shift would have silently spoiled every daily report at
# once. Rows written before this card have ten fields and no names; a reader must take both
# lengths, and an empty eleventh field means "green", while a MISSING one means "we did not
# record names then". Why it exists: of 352 full runs in the log 34 were red and 33 of those
# fell with exactly ONE test, every time a different run of the same tree - and the log said
# how many fell, never which. Names are comma-separated, the first ten of them, then
# "...and N more": a log line is a line, not a page. The file lives OUTSIDE the repository
# (TEST_RUN_LOG overrides) and is written by this wrapper, not by Tests\TestCase: only
# the wrapper knows the host, the prefix, the ceiling and the exit code of the WHOLE run,
# while a TestCase runs once per worker and cannot see any of them.
#
# P-253: after a CLEAN run (exit 0) the databases of this prefix are dropped; after a failed, hung or killed
# run they stay. Old forgotten prefixes: php artisan runs:leftovers --stale [--older-than=<hours>] [--apply].
#
# Full "is anyone running tests" check is TWO commands, never one:
#   docker compose exec app ps ax | grep -E 'paratest|artisan test'
#   docker ps --format '{{.Names}}' | grep -- '-run-'
# The first sees only the `app` service; a run in a one-off container
# (`docker compose run --rm`, name like mandrivnyk-app-run-…) is invisible to it.
# To see WHERE a live run goes, read /proc/<pid>/environ (DB_HOST, DB_DATABASE),
# not the command line. Do not glue the check and the run into one command line.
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

run_log="${TEST_RUN_LOG:-$HOME/.local/state/mandrivnyk/test-runs.log}"
started=$SECONDS
# P-587: the journal lives on the HOST and the container cannot see it, so every writer leaves a copy where the
# container reads - storage/app/test-runs.tsv, the same «host writes, container reads» as task-dates.tsv and
# backup-state.tsv. It is a copy, not a second format: the daily report parses these very columns.
# Why here and not by hand: the hand-made copy of 2026-10-29 was three days stale by 01.11, and the daily report
# then printed «прогони збірки 0» on a day with 33 runs (P-587). A copy that every run refreshes cannot rot.
export_run_log() {
  [ -f "$run_log" ] || return 0
  mkdir -p storage/app 2>/dev/null || return 0
  cp -- "$run_log" storage/app/test-runs.tsv 2>/dev/null || true
}

# note_run <processes> <tests> <assertions> <failed> <exit> <outcome> [failed test names]
note_run() {
  mkdir -p "$(dirname "$run_log")" 2>/dev/null || return 0
  printf '%s\t%s\t%s\t%s\t%s\t%s\t%s\t%s\t%s\t%s\t%s\n' "$(date +%Y-%m-%dT%H:%M:%S)" "$prefix" "${host:-?}" "$1" "$2" "$3" "$4" "$((SECONDS - started))" "$5" "$6" "${7:-}" >> "$run_log" 2>/dev/null || true
  export_run_log
}

procs="${TEST_PROCESSES:-24}"
if ! [[ "$procs" =~ ^[1-9][0-9]*$ ]]; then
  echo "[test-parallel] TEST_PROCESSES must be a positive integer, got '$procs'" >&2
  note_run "$procs" - - - 2 refused
  exit 2
fi

host="${TEST_DB_HOST:-mariadb-test}"
if [[ "$host" == "mariadb-test" ]] && ! docker compose ps --format '{{.Service}} {{.State}}' | grep -q '^mariadb-test running'; then
  echo "[test-parallel] the in-memory test database is not running. Start it: docker compose --profile test up -d --no-deps --wait mariadb-test  (or TEST_DB_HOST=mariadb for the real server)" >&2
  exit 1
fi

on_purpose=()
if [[ "$host" == "mariadb" ]]; then
  on_purpose=(-e "TEST_DB_ON_WORKING_SERVER=yes")
  echo "[test-parallel] TEST_DB_HOST=mariadb: on purpose, the WORKING server; the sweep (runs:leftovers --stale) will not clean these databases." >&2
fi

if [[ "${1:-}" == "--check" ]]; then
  exec docker compose exec -T -e "DB_DATABASE=$prefix" -e "DB_HOST=$host" "${on_purpose[@]}" app php tools/test-databases.php --check "$procs" </dev/null
fi

docker compose exec -T -e "DB_DATABASE=$prefix" -e "DB_HOST=$host" "${on_purpose[@]}" app php tools/test-databases.php "$procs" </dev/null || {
  echo "[test-parallel] databases are not ready — the run was NOT started." >&2
  note_run "$procs" - - - 1 no-databases
  exit 1
}

limit="${TEST_RUN_TIMEOUT:-1200}"
out="$(mktemp)"
trap 'rm -f "$out"' EXIT
docker compose exec -T -e "DB_DATABASE=$prefix" -e "DB_HOST=$host" "${on_purpose[@]}" app timeout "$limit" php artisan test --parallel --processes="$procs" "$@" </dev/null | tee "$out"
code=${PIPESTATUS[0]}
if [[ $code -eq 124 ]]; then
  echo "[test-parallel] KILLED after ${limit}s: the run hung. Stop the processes, list the databases of '$prefix', run again with the same prefix (CLAUDE.md)." >&2
fi

# paratest prints either "OK (N tests, M assertions)" or "Tests: N, Assertions: M, Failures: F, Errors: E, …".
clean="$(sed 's/\x1b\[[0-9;]*m//g' "$out")"
tests=-; asserts=-; failed=0
if line="$(grep -E '^OK \([0-9]+ tests?, [0-9]+ assertions?\)' <<<"$clean" | tail -n 1)" && [[ -n "$line" ]]; then
  tests="$(sed -E 's/^OK \(([0-9]+) test.*/\1/' <<<"$line")"
  asserts="$(sed -E 's/.*, ([0-9]+) assertion.*/\1/' <<<"$line")"
elif line="$(grep -E '^Tests: [0-9]+, Assertions: [0-9]+' <<<"$clean" | tail -n 1)" && [[ -n "$line" ]]; then
  tests="$(sed -E 's/^Tests: ([0-9]+),.*/\1/' <<<"$line")"
  asserts="$(sed -E 's/.*Assertions: ([0-9]+).*/\1/' <<<"$line")"
  f="$(sed -nE 's/.*Failures: ([0-9]+).*/\1/p' <<<"$line")"; e="$(sed -nE 's/.*Errors: ([0-9]+).*/\1/p' <<<"$line")"
  failed=$(( ${f:-0} + ${e:-0} ))
fi
if [[ $code -eq 124 ]]; then outcome=killed; elif [[ $code -eq 0 ]]; then outcome=ok; else outcome=failed; fi

# P-511: the names of the tests that fell, for the eleventh field. The parsing lives in PHP
# (App\Support\Testing\FallenTests) so that the suite can measure it; this is the one call.
# A failure HERE must not change the run's own verdict, so the field simply stays empty.
# The gate is the EXIT CODE, not the parsed count: a run that died before printing its summary
# has `failed` at 0 and may still have named what fell.
fallen=""
if [[ $code -ne 0 ]]; then
  fallen="$(docker compose exec -T app php tools/fallen-tests.php <<<"$clean" 2>/dev/null | tr -d '\t\n')" || fallen=""
fi
note_run "$procs" "$tests" "$asserts" "$failed" "$code" "$outcome" "$fallen"

# P-253: a run that finished clean takes its databases with it. A run that failed, hung or was killed keeps
# them: that is what is left to look at, and `runs:leftovers --stale` takes them once they are old.
# The drop goes through the connection to the shared test database, not to the prefix being dropped
# (the command refuses to drop the database it is connected to), and through the same refusals as `--drop=`.
if [[ "$outcome" == ok ]]; then
  docker compose exec -T -e "DB_DATABASE=mandrivnyk_app_test" -e "DB_HOST=$host" app php artisan runs:leftovers --drop="$prefix" --yes </dev/null \
    || echo "[test-parallel] the databases of '$prefix' were NOT removed (see above); runs:leftovers --stale takes them later." >&2
fi
exit $code
