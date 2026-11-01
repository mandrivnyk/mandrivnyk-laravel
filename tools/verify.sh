#!/usr/bin/env bash
# P-375: the ONE entry to "check everything". Run by a person, by an agent, by whoever
# publishes - the same command, the same steps. It is a step of the publication order,
# BEFORE `git push origin main` (CLAUDE.md), not a git hook (owner's decision 2026-10-19).
#
#   tools/verify.sh [prefix]          # prefix of the test databases; default: the first FREE slot of
#                                     # mandrivnyk_app_test_verify, _verify2, _verify3, _verify4 (P-564)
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
#
# P-564: two gates on ONE prefix destroy each other. 29.10 two runs of this file stood on mandrivnyk_app_test_verify
# 23 seconds apart, shared its 24 working databases and re-made tables under each other's feet: 761 and 1193 failures
# of 5038, 39 189 assertions instead of 47 021, while the very same tests were green twice on a clean prefix.
# The default prefix is therefore a SLOT of a small fixed pool, not one shared name. A slot is taken when
#   (a) another gate holds its flock (the kernel drops it when the holder dies, so a killed gate leaves NOTHING
#       behind - this is not the lock P-553 forbade, which outlived the run; and nobody WAITS for it: a busy slot
#       just makes this gate take the next one, so two honest runs go side by side), or
#   (b) a process in the app container already has DB_DATABASE=<slot> or <slot>_test_N (a run started by hand with
#       that prefix, which holds no flock).
# Why a pool and not a prefix per RUN: a new prefix costs more than an old one (199 s against 110-114 s, measured
# 29.10 on the same tests in a quiet container), and the gate runs before every push. Slots are paid for once each.
# All four taken: a one-off prefix _verify<pid> (dropped after a clean run, like every other). An EXPLICIT prefix
# is used as given, but a busy one is REFUSED (exit 2): two runs there are certain to spoil each other.
# The shared mandrivnyk_app_test (the browser run uses it, .env.dusk.local) is never a slot.
set -uo pipefail

cd "$(dirname "$0")/.."

slot_dir="${GATE_SLOT_DIR:-$HOME/.local/state/mandrivnyk}"
slot_base="mandrivnyk_app_test_verify"
# live_db_names: every DB_DATABASE found in the environment of the processes of the app container, one per line.
live_db_names() {
  docker compose exec -T app sh -c 'for p in /proc/[0-9]*; do tr "\0" "\n" < "$p/environ" 2>/dev/null | grep "^DB_DATABASE="; done' </dev/null 2>/dev/null | sed 's/^DB_DATABASE=//'
}
# claim_slot <prefix>: 0 and the flock held on fd 9 when free; 1 when taken. Nothing is written to the repository.
claim_slot() {
  mkdir -p "$slot_dir" 2>/dev/null || return 0
  { exec 9>"$slot_dir/gate-slot-$1.lock"; } 2>/dev/null || return 0
  flock -n 9 || return 1
  if live_db_names | grep -qE "^$1(_test_[0-9]+)?$"; then flock -u 9; return 1; fi
  return 0
}
if [[ -n "${1:-}" ]]; then
  prefix="$1"
  slot_note="explicit prefix"
  if ! claim_slot "$prefix"; then
    echo "!! verify: the prefix $prefix is in use by another run right now - two runs there spoil each other. Give another prefix or none." >&2
    exit 2
  fi
else
  prefix=""
  for suffix in "" 2 3 4; do
    cand="$slot_base$suffix"
    if claim_slot "$cand"; then prefix="$cand"; break; fi
  done
  if [[ -n "$prefix" ]]; then
    slot_note="free slot"
  else
    prefix="${slot_base}$$"; slot_note="all four slots taken: one-off prefix"
    claim_slot "$prefix" || true
  fi
fi
echo "== verify: databases of this run: $prefix ($slot_note)"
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
  # P-587: and the copy the container reads goes with it - see tools/test-parallel.sh for why it is not done by hand.
  # The file is git-ignored (storage/app/*), so the `tree` step above does not see it and this cannot redden the gate.
  [ -f "$gate_log" ] && mkdir -p storage/app 2>/dev/null && cp -- "$gate_log" storage/app/test-runs.tsv 2>/dev/null || true
}
on_exit() {
  local rc=$?
  rm -rf "$snap_dir"; rm -f "${dates:-/nonexistent}.$$" 2>/dev/null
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

# P-564: the dates file is the one thing two gates still share (the tests do not read it: under APP_ENV=testing
# storage_path() is per prefix). It is therefore replaced ATOMICALLY - built beside, then renamed over - so that a
# board step of the other gate never reads a file the first one has just truncated. Both build it from the same HEAD.
dates_step() {
  local tmp="$dates.$$"
  tools/task-dates.sh > "$tmp"; local rc=$?
  if [[ $rc -eq 0 ]]; then mv -f "$tmp" "$dates"; rc=$?; else rm -f "$tmp"; fi
  return $rc
}
board_step() { docker compose exec -T app php artisan docs:tasks:check --dates="$dates" </dev/null; }
deps_step() { docker compose exec -T app php artisan deps:audit </dev/null; }
# P-528: the style, under the gate by the owner decision of 28.10. `--test` CHANGES NOTHING - it only names
# the files that are not by the rule, so the "tree" row stays green. The preset is pint own default: there is
# no pint.json, and writing one to fit a file is a separate decision, not a step of this gate.
style_step() { docker compose exec -T app ./vendor/bin/pint --test </dev/null; }

# P-553: who else was running tests a moment ago. READS the run journal, writes nothing (the "tree" row and the
# journal format stay as they were), blocks nothing, asks nothing. Prints the newest row of the last FRESH_SECONDS
# whose prefix (field 2) is NOT ours - any host, a gate row of another prefix included; our own rows, our previous
# gate row among them, are never "someone else". A missing or empty journal gives nothing.
# 300 s: a full run takes ~115 s (CLAUDE.md, 26.10) and the gate ~130 s, and a row is written when a run ENDS - so a
# row younger than ~2.5 full runs means a session that is working right now (its next run is minutes away, and the
# one that just finished may be followed by another). Older than that is history, not company.
FRESH_SECONDS=300
foreign_row() {
  [[ -r "$gate_log" ]] || return 0
  local cutoff
  cutoff="$(date -d "-${FRESH_SECONDS} seconds" +%Y-%m-%dT%H:%M:%S 2>/dev/null)" || return 0
  tail -n 200 "$gate_log" 2>/dev/null | awk -F'\t' -v c="$cutoff" -v p="$prefix" '$1 >= c && $2 != p { last = $0 } END { if (last != "") print last }'
}
describe_foreign() { # <row> -> "at <time>, prefix <prefix>"
  local ts pf
  ts="$(printf '%s' "$1" | cut -f1)"; pf="$(printf '%s' "$1" | cut -f2)"
  echo "at ${ts//T/ }, prefix ${pf}"
}
start_foreign="$(foreign_row)"
if [[ -n "$start_foreign" ]]; then
  echo "== verify: note - the run journal has a fresh row of ANOTHER prefix, $(describe_foreign "$start_foreign"): someone else may be working in this tree; the run goes on"
fi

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
# P-564: the closing table says it too. The notice of P-553 used to be one line BEFORE the first step; whoever reads
# the end never saw it. Now the end repeats it, from the journal as it stands NOW (the other run may have started
# or finished during ours), and names the prefix of THIS run, so two results side by side can be told apart.
end_note="$(foreign_row)"; [[ -n "$end_note" ]] || end_note="$start_foreign"
echo "бази цього прогону: $prefix"
if [[ -n "$end_note" ]]; then
  echo "поряд був чужий прогін ($(describe_foreign "$end_note")): його бази не ваші, але дерево спільне - дивіться рядок tree"
fi
if [[ $tree_code -ne 0 ]]; then
  {
    echo "!! verify: the tree MOVED under the run - this result describes no single state of it"
    if [[ "$head_before" != "$head_after" ]]; then
      echo "   HEAD changed: ${head_before#HEAD } -> ${head_after#HEAD }"
    else
      echo "   HEAD did not change"
    fi
    # P-553: say whose paths they are. HEAD did not move => no commit of ours can explain them.
    end_foreign="$(foreign_row)"; [[ -n "$end_foreign" ]] || end_foreign="$start_foreign"
    if [[ "$head_before" == "$head_after" ]]; then
      echo "   none of these paths can come from our commits (HEAD did not move): the most likely cause is another session's work"
    else
      committed="$(git diff --name-only "${head_before#HEAD }" "${head_after#HEAD }" 2>/dev/null | LC_ALL=C sort -u)"
    fi
    if [[ -n "$end_foreign" ]]; then
      echo "   the run journal has a fresh row of another prefix, $(describe_foreign "$end_foreign")"
    else
      echo "   the run journal has no fresh row of another prefix (the other writer may not run tests, or not through the journal)"
    fi
    echo "   paths that differ between the start and the end of the run:"
    paths="$(LC_ALL=C comm -3 "$snap_dir/b" "$snap_dir/a" | sed -e 's/^\t*//' -e 's/^.. //' -e 's/\t.*$//' | LC_ALL=C sort -u)"
    if [[ -n "$paths" ]]; then
      if [[ "$head_before" != "$head_after" ]]; then
        while IFS= read -r pth; do
          if printf '%s\n' "$committed" | grep -qxF -- "$pth"; then echo "     $pth   (in the commits of the run)"; else echo "     $pth   (NOT in the commits of the run - someone else's?)"; fi
        done <<< "$paths"
      else
        echo "$paths" | sed 's/^/     /'
      fi
    else echo "     (none - only HEAD moved)"; fi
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
