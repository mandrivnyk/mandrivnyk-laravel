#!/usr/bin/env bash
# P-375: the ONE entry to "check everything". Run by a person, by an agent, by whoever
# publishes - the same command, the same steps. It is a step of the publication order,
# BEFORE `git push origin main` (CLAUDE.md), not a git hook (owner's decision 2026-10-19).
#
#   tools/verify.sh [prefix]          # prefix of the test databases, default mandrivnyk_app_test_verify
#
# Runs on the HOST (docker compose), like tools/test-parallel.sh. Steps, in this order:
#   1. dates     tools/task-dates.sh > storage/app/task-dates.tsv        (~4 s, host order)
#   2. board     artisan docs:tasks:check --dates=…                      (~1 s, no --write)
#   3. deps      artisan deps:audit                                      (~1 s, needs the network)
#   4. tests     tools/test-parallel.sh <prefix>                         (~2 min, quiet container)
# A failed step does NOT stop the rest: all four run, so one red does not hide another.
# Each failure is printed as it happens, and again in the closing table. The exit code is 0
# only when every step gave 0; otherwise 1 - `tools/verify.sh && git push origin main`.
# The tests are NOT redefined here: this file calls tools/test-parallel.sh, never `artisan test`.
# Needs no key of Nova Poshta and no legacy database; it does need the test database server
# (`mariadb-test`) and the network for the advisory lookup of deps:audit.
# Does not check that the container is quiet - that stays a separate command (CLAUDE.md) - but it
# SAYS SO on every run, green ones included (owner's decision 19.10): a green run in a BUSY
# container measures someone else's work along with its own and looks exactly like an honest one.
set -uo pipefail

cd "$(dirname "$0")/.."

prefix="${1:-mandrivnyk_app_test_verify}"
dates="storage/app/task-dates.tsv"
names=(); codes=(); secs=()

# step <name> <command…>: run, remember the exit code, never abort.
step() {
  local name="$1"; shift
  local t=$SECONDS
  echo "== verify: $name"
  "$@"
  local code=$?
  names+=("$name"); codes+=("$code"); secs+=("$((SECONDS - t))")
  [[ $code -ne 0 ]] && echo "!! verify: $name FAILED (exit $code)" >&2
  return 0
}

dates_step() { tools/task-dates.sh > "$dates"; }
board_step() { docker compose exec -T app php artisan docs:tasks:check --dates="$dates" </dev/null; }
deps_step() { docker compose exec -T app php artisan deps:audit </dev/null; }

step dates dates_step
if [[ "${codes[0]}" -eq 0 ]]; then
  step board board_step
else
  names+=(board); codes+=(1); secs+=(0)
  echo "!! verify: board NOT run - the dates file was not made" >&2
fi
step deps deps_step
step tests tools/test-parallel.sh "$prefix"

fail=0
echo
echo "== verify: result"
for i in "${!names[@]}"; do
  if [[ "${codes[$i]}" -eq 0 ]]; then s=ok; else s="FAILED (exit ${codes[$i]})"; fail=1; fi
  printf '  %-6s %-18s %4ss\n' "${names[$i]}" "$s" "${secs[$i]}"
done
echo
# P-375, owner's decision: what the entry did NOT check is named on every run, green ones included.
echo 'тиші контейнера не перевірено; у шумному контейнері це «зелено» нічого не означає'
echo '  (окремою командою: docker compose exec app ps ax | grep -E "paratest|artisan test")'
if [[ $fail -ne 0 ]]; then echo "== verify: RED - do not push" >&2; exit 1; fi
echo "== verify: green"
