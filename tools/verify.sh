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
#   4. style     ./vendor/bin/pint --test                                 (~5 s, writes nothing)
#   5. tests     tools/test-parallel.sh <prefix>                         (~2 min, quiet container)
#   6. tree      (P-397) the tree at the end equals the tree at the start
# A failed step does NOT stop the rest: every one of them runs, so one red does not hide another.
# Each failure is printed as it happens, and again in the closing table. The exit code is 0
# only when every row gave ok; otherwise 1 - `tools/verify.sh && git push origin main`.
# The tests are NOT redefined here: this file calls tools/test-parallel.sh, never `artisan test`.
# Needs no key of Nova Poshta and no legacy database; it does need the test database server
# (`mariadb-test`) and the network for the advisory lookup of deps:audit.
# Does not check that the container is quiet - that stays a separate command (CLAUDE.md) - but it
# SAYS SO on every run, green ones included (owner's decision 19.10): a green run in a BUSY
# container measures someone else's work along with its own and looks exactly like an honest one.
#
# P-397: the same candour about the TREE. A snapshot is taken before step 1 and after step 4: HEAD plus
# every path git reports (tracked changes and untracked files), each with the hash of its CONTENT - a
# second edit of an already-dirty file keeps its status line, and only the hash shows it. If the two
# differ the "tree" row is RED, the exit code is 1, and the paths (and whether HEAD moved) are named:
# a green that cannot be ascribed to one state of the tree gives no right to push. What the detector
# does NOT see is named on every run: whatever git ignores (public/css/app/, vendor/, and this file's own
# storage/app/task-dates.tsv, which is why verify's own trace never counts as movement).
set -uo pipefail

cd "$(dirname "$0")/.."

prefix="${1:-mandrivnyk_app_test_verify}"
dates="storage/app/task-dates.tsv"
names=(); codes=(); secs=()

snap_dir="$(mktemp -d)"
started=$SECONDS
gate_noted=0

# P-522: the gate leaves its OWN row in the run journal (the file tools/test-parallel.sh writes to), so that the
# verdict can be re-read when the terminal is gone and does not depend on whoever read the exit code. Same
# eleven tab-separated fields as a run row (P-511), but it is a DIFFERENT KIND of row and says so in field 3:
#   1 time  2 prefix  3 host = "gate"  4-6 "-" (no processes, tests or assertions)  7 number of failed steps
#   8 seconds  9 exit code  10 gate-green | gate-red | gate-killed
#   11 the step that fell FIRST ("dates:1"), then every step with its code ("dates=1 board=0 …"); empty when green
# The readers of the journal skip host "gate" (FlakyRuns, DailyReport::runs, tools/task-dates.sh), so a gate row is
# never counted as a test run. The row is written from the EXIT trap: whoever masks the exit code afterwards
# (`; echo`) cannot unwrite it, and a gate killed by `timeout` (SIGTERM) still leaves a row, as gate-killed.
gate_log="${TEST_RUN_LOG:-$HOME/.local/state/mandrivnyk/test-runs.log}"
# note_gate <outcome> <exit code> <failed steps> <detail>
note_gate() {
  gate_noted=1
  mkdir -p "$(dirname "$gate_log")" 2>/dev/null || return 0
  printf '%s\t%s\tgate\t-\t-\t-\t%s\t%s\t%s\t%s\t%s\n' "$(date +%Y-%m-%dT%H:%M:%S)" "$prefix" "$3" "$((SECONDS - started))" "$2" "$1" "$4" >> "$gate_log" 2>/dev/null || true
}
on_exit() {
  local rc=$?
  rm -rf "$snap_dir"
  # reached only when the script ended before its own verdict: SIGTERM/SIGINT or an unexpected abort
  if [[ $gate_noted -eq 0 ]]; then
    local d="" i
    for i in "${!names[@]}"; do d+="${d:+ }${names[$i]}=${codes[$i]}"; done
    note_gate gate-killed "$rc" "$(( ${#names[@]} ))" "interrupted${d:+ after $d}"
  fi
}
trap on_exit EXIT
trap 'exit 143' TERM
trap 'exit 130' INT

# snapshot <file>: "HEAD <sha>", then one line per path git reports: "<XY> <path><TAB><content hash>".
snapshot() {
  {
    echo "HEAD $(git rev-parse HEAD 2>/dev/null || echo none)"
    local entry xy path skip=0
    while IFS= read -r -d '' entry; do
      if [[ $skip -eq 1 ]]; then skip=0; continue; fi # the original path of a rename or copy
      xy="${entry:0:2}"; path="${entry:3}"
      if [[ "$xy" == R* || "$xy" == C* || "$xy" == ?R || "$xy" == ?C ]]; then skip=1; fi
      if [[ -f "$path" || -L "$path" ]]; then
        printf '%s %s\t%s\n' "$xy" "$path" "$(git hash-object --no-filters -- "$path" 2>/dev/null)"
      else
        printf '%s %s\t-\n' "$xy" "$path"
      fi
    done < <(git status --porcelain -z --untracked-files=all 2>/dev/null)
  } > "$1"
}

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
# P-528: the style, under the gate by the owner decision of 28.10. `--test` CHANGES NOTHING - it only names
# the files that are not by the rule, so the "tree" row stays green. The preset is pint own default: there is
# no pint.json, and writing one to fit a file is a separate decision, not a step of this gate.
style_step() { docker compose exec -T app ./vendor/bin/pint --test </dev/null; }

snapshot "$snap_dir/before"

step dates dates_step
if [[ "${codes[0]}" -eq 0 ]]; then
  step board board_step
else
  names+=(board); codes+=(1); secs+=(0)
  echo "!! verify: board NOT run - the dates file was not made" >&2
fi
step deps deps_step
# P-528: before the tests on purpose - seconds against two minutes, so a red style is known early.
step style style_step
step tests tools/test-parallel.sh "$prefix"

# P-397: the last row.
snapshot "$snap_dir/after"
head_before="$(sed -n 1p "$snap_dir/before")"
head_after="$(sed -n 1p "$snap_dir/after")"
tail -n +2 "$snap_dir/before" | LC_ALL=C sort > "$snap_dir/b"
tail -n +2 "$snap_dir/after" | LC_ALL=C sort > "$snap_dir/a"
tree_code=0
if [[ "$head_before" != "$head_after" ]] || ! cmp -s "$snap_dir/b" "$snap_dir/a"; then tree_code=1; fi
names+=(tree); codes+=("$tree_code"); secs+=(0)

fail=0
echo
echo "== verify: result"
first=""; detail=""; nfail=0
for i in "${!names[@]}"; do
  if [[ "${codes[$i]}" -eq 0 ]]; then s=ok; else s="FAILED (exit ${codes[$i]})"; fail=1; nfail=$((nfail + 1)); [[ -n "$first" ]] || first="${names[$i]}:${codes[$i]}"; fi
  detail+="${detail:+ }${names[$i]}=${codes[$i]}"
  printf '  %-6s %-18s %4ss\n' "${names[$i]}" "$s" "${secs[$i]}"
done
echo
if [[ $tree_code -ne 0 ]]; then
  {
    echo "!! verify: the tree MOVED under the run - this result describes no single state of it"
    if [[ "$head_before" != "$head_after" ]]; then
      echo "   HEAD changed: ${head_before#HEAD } -> ${head_after#HEAD }"
    else
      echo "   HEAD did not change"
    fi
    echo "   paths that differ between the start and the end of the run:"
    paths="$(LC_ALL=C comm -3 "$snap_dir/b" "$snap_dir/a" | sed -e 's/^[[:space:]]*//' -e 's/^.. //' -e 's/\t.*$//' | LC_ALL=C sort -u)"
    if [[ -n "$paths" ]]; then echo "$paths" | sed 's/^/     /'; else echo "     (none - only HEAD moved)"; fi
  } >&2
fi
# P-375, owner's decision: what the entry did NOT check is named on every run, green ones included.
echo 'тиші контейнера не перевірено; у шумному контейнері це «зелено» нічого не означає'
echo '  (окремою командою: docker compose exec app ps ax | grep -E "paratest|artisan test")'
# P-397: and the limit of the tree detector, in the same way.
echo 'дерево перевірено лише в межах того, що бачить git (HEAD, змінене й нове, разом із вмістом);'
echo '  ігноровані git-ом файли (public/css/app/, vendor/, storage/app/task-dates.tsv) пройдуть повз'
# P-552: how far the schema dump has fallen behind the migrations. A line, not a step: it reads two files and
# writes nothing (the "tree" row cannot see it), and the dump is NOT regenerated here - that rewrites a 118 KB
# tracked file under the run. The guard that goes red above the limit is tests/Feature/Docs/SchemaDumpIsFreshTest.php.
lag_out="$(tools/schema-lag.sh 2>/dev/null)"; lag_rc=$?
if [[ $lag_rc -eq 0 ]]; then
  lag="$(printf '%s\n' "$lag_out" | head -n 1)"
  lag_limit="$(grep -oE 'LAG_LIMIT = [0-9]+' tests/Feature/Docs/SchemaDumpIsFreshTest.php 2>/dev/null | grep -oE '[0-9]+$')"
  echo "дамп схеми: бракує міграцій — $lag${lag_limit:+ (сторож червоніє понад $lag_limit)}; оновлення: tools/schema-dump.sh, потім закомітити database/schema/mariadb-schema.sql"
else
  echo 'відставання дампа схеми невідоме (tools/schema-lag.sh не зміг прочитати дамп чи міграції)'
fi
if [[ $fail -ne 0 ]]; then note_gate gate-red 1 "$nfail" "first:$first $detail"; else note_gate gate-green 0 0 ""; fi
if [[ $fail -ne 0 ]]; then echo "== verify: RED - do not push" >&2; exit 1; fi
echo "== verify: green"
