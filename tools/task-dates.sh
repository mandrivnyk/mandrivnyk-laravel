#!/usr/bin/env bash
# docs/tasks/M-03-tasks-report.md: dates of the task cards from git history.
#
# Runs on the HOST: the `app` container has no git, and the PHP command
# `docs:tasks:report` must not call it. Prints one line per card, tab-separated:
#
#   <ID> <date of the first commit that added the file> <date of the first commit
#   where the file has "Статус: done"> <number of commits touching the file>
#   <number of code commits about the card> <their short hashes, comma-separated>
#   <the self-reported trailers of those commits>
#
# The third field is empty while the card is not closed. The last two fields are
# docs/tasks/M-06-check-against-repo.md: a "code commit about the card" is a
# commit that (a) STARTS the first non-empty line of its body with the card's ID
# (one or several IDs joined by commas: "P-52, P-53."), and (b) touches at least
# one file outside docs/ **other than CLAUDE.md**. That exception is here because a
# docs commit that also records a lesson in CLAUDE.md would otherwise count as the
# card's code — it happened to P-115 on 2026-10-04, which then showed two code
# commits for one piece of work. A commit that changes nothing but CLAUDE.md and
# docs/ wrote no code, whatever its message opens with. `.claude/` counts as not-code
# for the same reason (M-17): an agent definition is configuration, not the card's work,
# and no commit bound to a card touches only `.claude/` (measured 2026-10-06, 0 of them).
# An ID further along that line ("P-53. P-48 told ...")
# or deeper in the body is a mention of a neighbour, not a commit about it. A
# commit with no ID in that place is invisible by design. Dates are YYYY-MM-DD
# (author date).
#
# docs/tasks/COMMITS.tsv names the commits that convention missed: `<hash> <ID>`, one
# per line, `#` for comments, several IDs joined by commas. It exists because five
# commits of 2026-10-04 were written without the ID and are already in origin/main, so
# correcting them in place would mean force-pushing published history. An entry wins
# over the message, which also settles a commit whose body OPENS with a neighbour's ID
# and would otherwise be filed under that neighbour. The file is for history only: a
# commit written to the convention needs no entry, so the list has an end.
#
# The last field is docs/tasks/M-08-agent-trailers.md: what the commits SAY about
# who did the work and for how long, one entry per code commit, in the same order
# as the hashes, entries joined by ";", parts of an entry joined by "|":
#
#   <short hash>|<duration as written>|<agent>|<agent>...
#
# The commit message carries two trailers next to Co-Authored-By (the same last
# paragraph, or git does not see them as trailers):
#
#   Agent: etl-builder (sonnet)     one line per agent; several lines = several agents
#   Duration: 22m11s                 one line; Nh Nm Ns in that order, any part optional
#
# A commit without them still has its entry: "abc1234|" with no duration and no
# agents. EMPTY means "nobody signed it", never zero. The duration is copied as
# written, not parsed or normalised: the PHP side (App\Support\Docs\TaskDates) decides
# whether it is a duration, so garbage ("Duration: невідомо") stays visible there
# and does not turn into 0. Only the first Duration line is read. The values are
# the executor's own claim, not a measurement git can repeat; they are a separate
# field from the dates on purpose (a card's age comes from git and can be checked,
# the duration cannot: ADR 0030). A "|", ";" or tab inside a value becomes a space.
# M-17: besides the card lines the file carries the commits that NAMED a card and were
# not bound to one, as `!unbound <short hash> <ID>,<ID>... <subject>`. A commit qualifies
# when its SUBJECT names an existing card, nothing binds it (neither the body rule above
# nor COMMITS.tsv), and it wrote code. The subject, not the whole message: a body that
# mentions a neighbour is a mention by design (M-06), and over the whole message the
# current history gives 49 such commits against 0 for the subject (measured 2026-10-06; the
# card says 51, which is the same count taken before `.claude/` stopped being code):
# "see docs/tasks/P-01-pricing-service.md" and "P-64 made that visible" are references,
# not attributions that failed.
# A `!unbound-scan` line is written every time, findings or none, so a reader can tell
# "this file was built by a script that looks" from "this file is older than M-17" —
# without it zero findings and no scan at all would look the same, and the rule would
# pass in silence, which is the very failure M-17 exists to end.
# Readers that only want the card rows skip any line whose first field is not an ID.
#
# Before the card lines comes one comment line, `# built <ISO time> HEAD <short hash>`:
# when the file was made (P-81: the Розробка screen prints it). Readers skip lines
# that start with "#".
#
# Usage:
#
#   tools/task-dates.sh > /tmp/task-dates.tsv
#   docker compose exec app php artisan docs:tasks:report --dates=/tmp/task-dates.tsv
#
# P-206: history is read in three streams, not by a `git` call per commit and per card:
# one `git log` over every non-merge commit (hash, subject, trailers, body and file list
# together), one over docs/tasks (dates and counts of every card), one `-G` log for the
# commits that wrote a "Статус: done" line. The output is byte for byte what the
# per-commit and per-card calls gave. Nothing is kept between runs.
#
# The file is derived and is not committed; the report is. (Note: the app
# container sees the repository directory, not the host's /tmp: write the file
# inside the repository, e.g. storage/app/task-dates.tsv, which is ignored.)
set -euo pipefail

repo="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
tasks="docs/tasks"

cd "$repo"

# The IDs that exist as cards. M-17 reports only mentions of a real card, so that
# "ADR-0014" or "UTF-8" in a subject is not read as one.
declare -A known=()
for path in "$tasks"/[A-Z]-[0-9][0-9]*-*.md; do
    file="$(basename "$path")"
    [[ "$file" =~ ^([A-Z]-[0-9]{2,})-.+\.md$ ]] && known["${BASH_REMATCH[1]}"]=1
done

# ID -> short hashes of the code commits about it (see the header)
declare -A code_commits=()
# ID -> their trailer entries (see the header)
declare -A code_trailers=()

sep=$'\x01'

# P-206: these helpers run in the shell itself, no process per call. They set a variable
# instead of printing, because a command substitution is a process too.

# trimmed <value>: "\t", "|" and ";" become spaces, then leading and trailing whitespace goes.
trimmed=""
trim_value() {
    local v="${1//[$'\t|;']/ }"
    v="${v#"${v%%[![:space:]]*}"}"
    v="${v%"${v##*[![:space:]]}"}"
    trimmed="$v"
}

# first_line <text>: the first line that is not blank, or nothing.
first_line=""
first_nonblank() {
    local l
    first_line=""
    while IFS= read -r l; do
        [[ $l =~ ^[[:space:]]*$ ]] && continue
        first_line="$l"
        return 0
    done <<<"$1"
}

# ids_in <text>: the card IDs in it, one per line, in order of appearance.
ids_in() {
    local rest="$1"
    while [[ $rest =~ ([A-Z]-[0-9]{2,}) ]]; do
        printf '%s\n' "${BASH_REMATCH[1]}"
        rest="${rest#*"${BASH_REMATCH[1]}"}"
    done
}

# One trailer entry for a commit: <short hash>|<duration>|<agent>|<agent>...
# from the already extracted trailer values (duration lines, agent lines).
entry=""
trailer_entry() {
    local hash="$1" durations="$2" agents="$3" agent
    first_nonblank "$durations"
    trim_value "$first_line"
    entry="${hash:0:7}|$trimmed"
    while read -r agent; do
        [ -n "${agent//[[:space:]]/}" ] || continue
        trim_value "$agent"
        entry="$entry|$trimmed"
    done <<<"$agents"
}
# First line: when and on which commit the file was built. The screen prints it, so
# stale data carries its own date (ADR 0030); readers skip lines starting with "#".
#
# M-14: the stamp is written in one zone whoever built the file. Since the button exists
# this script runs both on the host and inside the container, and the container is on UTC:
# the same instant would read two hours apart, and pressing the button would look like it
# made the data older. TASK_DATES_TZ overrides it.
printf '# built %s HEAD %s\n' "$(TZ="${TASK_DATES_TZ:-Europe/Kyiv}" date +%Y-%m-%dT%H:%M:%S%:z)" "$(git rev-parse --short HEAD)"

# M-17: this file was built by a script that scans for commits naming a card without
# being bound to one. The line is here even when it finds none.
printf '!unbound-scan\n'

# Hash -> IDs, from COMMITS.tsv (see the header). Keyed by the first 7 characters, so
# an entry may carry a short hash or a full one.
declare -A overrides=()
if [ -f "$tasks/COMMITS.tsv" ]; then
    while read -r ohash oids _; do
        case "$ohash" in ''|'#'*) continue ;; esac
        [ -n "$oids" ] || continue
        overrides["${ohash:0:7}"]="$oids"
    done < "$tasks/COMMITS.tsv"
fi

lead_re='^[A-Z]-[0-9]{2,}([[:space:]]*,[[:space:]]*[A-Z]-[0-9]{2,})*([^0-9]|$)'
mention_first_re='(^|[^A-Za-z0-9-])[A-Z]-[0-9]{2,}'
mention_next_re='[^A-Za-z0-9-][A-Z]-[0-9]{2,}'

# One record per commit, each opening with a NUL: hash, subject, Duration trailers, Agent
# trailers and body, separated by \x01, then git's own file list (--name-only). Merges
# are left out and renames are not detected, as the per-commit `git show` did.
# The last record has no NUL after it, so `read` fails on it with the text already read.
while IFS= read -r -d '' rec || [ -n "$rec" ]; do
    [ -n "$rec" ] || continue
    hash="${rec%%"$sep"*}";      rec="${rec#*"$sep"}"
    subject="${rec%%"$sep"*}";   rec="${rec#*"$sep"}"
    durations="${rec%%"$sep"*}"; rec="${rec#*"$sep"}"
    agents="${rec%%"$sep"*}";    rec="${rec#*"$sep"}"
    body="${rec%%"$sep"*}";      files="${rec#*"$sep"}"
    files="${files#"${files%%[!$'\n']*}"}"
    files="${files%"${files##*[!$'\n']}"}"

    first_nonblank "$body"
    first="$first_line"
    lead="${overrides[${hash:0:7}]:-}"
    if [ -z "$lead" ] && [[ $first =~ $lead_re ]]; then
        lead="${BASH_REMATCH[0]}"
    fi
    # A commit with no file at all counts as code, as it did when grep -v met its one
    # empty line: the test is "some line is neither docs/ nor CLAUDE.md nor .claude/".
    wrote_code=no
    while IFS= read -r f; do
        if [[ ! $f =~ ^docs/ && ! $f =~ ^CLAUDE\.md$ && ! $f =~ ^\.claude/ ]]; then
            wrote_code=yes
            break
        fi
    done <<<"$files"
    if [ -z "$lead" ]; then
        # M-17: the commit named a card in its subject and nothing bound it to one.
        [ "$wrote_code" = yes ] || continue
        named=""
        rest="$subject"
        # grep -o consumes the character before each match and "^" holds only at the
        # start of the line, so after the first match the other pattern is used.
        re="$mention_first_re"
        while [[ $rest =~ $re ]]; do
            matched="${BASH_REMATCH[0]}"
            rest="${rest#*"$matched"}"
            re="$mention_next_re"
            [[ $matched =~ [A-Z]-[0-9]{2,} ]]
            mention="${BASH_REMATCH[0]}"
            [ -n "${known[$mention]:-}" ] || continue
            case ",$named," in *",$mention,"*) ;; *) named="${named:+$named,}$mention" ;; esac
        done
        [ -n "$named" ] || continue
        printf '!unbound\t%s\t%s\t%s\n' "${hash:0:7}" "$named" "${subject//$'\t'/ }"
        continue
    fi
    if [ "$wrote_code" = yes ]; then
        trailer_entry "$hash" "$durations" "$agents"
        while read -r cid; do
            case ",${code_commits[$cid]:-}," in *",${hash:0:7},"*) ;; *)
                code_commits[$cid]="${code_commits[$cid]:+${code_commits[$cid]},}${hash:0:7}"
                code_trailers[$cid]="${code_trailers[$cid]:+${code_trailers[$cid]};}$entry" ;;
            esac
        done < <(ids_in "$lead")
    fi
done < <(git log --no-merges --no-renames --name-only \
    --format='%x00%H%x01%s%x01%(trailers:key=Duration,valueonly,unfold)%x01%(trailers:key=Agent,valueonly,unfold)%x01%b%x01')

# Dates and counts of every card from one pass over docs/tasks, oldest commit first:
# the date of the first commit that added the file and the number of commits touching it.
declare -A created=() commits=() closed=()
cdate=""
while IFS= read -r line; do
    [ -n "$line" ] || continue
    if [[ $line == "$sep"* ]]; then
        cdate="${line#"$sep"}"
        continue
    fi
    status="${line%%$'\t'*}"
    p="${line#*$'\t'}"
    commits["$p"]=$(( ${commits["$p"]:-0} + 1 ))
    [ "$status" = A ] && [ -z "${created["$p"]:-}" ] && created["$p"]="$cdate"
done < <(git -c core.quotepath=off log --reverse --no-renames --name-status --format='%x01%as' -- "$tasks")

# The date of the first commit whose file has a "Статус: done" line: the commits that
# added such a line, oldest first, and the first one met for a file wins. History is
# linear here (no merges), so the first commit to add the line is the first to have it.
done_re='^Статус:[[:space:]]*done'
cdate=""
cur=""
while IFS= read -r line; do
    if [[ $line == "$sep"* ]]; then
        cdate="${line#"$sep"}"
    elif [[ $line == 'diff --git a/'* ]]; then
        cur="${line#diff --git a/}"
        cur="${cur%% b/*}"
    elif [[ $line == +* && $line != '+++ '* ]]; then
        [[ ${line:1} =~ $done_re ]] || continue
        [ -n "${closed["$cur"]:-}" ] || closed["$cur"]="$cdate"
    fi
done < <(git -c core.quotepath=off log --reverse --no-renames -U0 -p --format='%x01%as' -G"$done_re" -- "$tasks/[A-Z]-[0-9][0-9]*-*.md")

# P-495: how long a card cost in test RUNS, read from the log every run already leaves
# (tools/test-parallel.sh, P-244). The log lives on the HOST, which is where this script runs; the
# `app` container never sees it. The join is the database prefix - `mandrivnyk_app_test_p481v` names
# P-481 - and that is a CONVENTION, so three things are deliberate here:
#   * a prefix that names no card (`_q`, `_verify`, `_srv`) belongs to NOBODY and is not given to a
#     neighbour because it ran next to one;
#   * a card with no run gets an EMPTY field, never 0: nought would claim the runs did not happen,
#     while the truth is that we do not know of any;
#   * a run that went red cost its time too and is counted - hiding it would make a card that fell
#     over five times look cheap.
declare -A test_seconds test_runs
run_log="${TEST_RUN_LOG:-$HOME/.local/state/mandrivnyk/test-runs.log}"
if [[ -r "$run_log" ]]; then
  # P-511 appended an ELEVENTH field (the names of the tests that fell). It is read into a
  # variable of its own so that `read` does not pour it into _outcome; nothing here uses either.
  while IFS=$'\t' read -r _when prefix _host _procs _tests _asserts _failed secs _code _outcome _fallen; do
    # P-522: a row of the gate (host "gate") is not a test run of a card
    [[ "$_host" == gate ]] && continue
    # the card id comes out of BASH_REMATCH NOW: the next match would overwrite it, and that
    # pattern has no group at all, so ${BASH_REMATCH[1]} would be unset under set -u
    [[ "$prefix" =~ _p([0-9]+) ]] || continue
    card="P-${BASH_REMATCH[1]}"
    [[ "$secs" =~ ^[0-9]+$ ]] || continue
    test_seconds[$card]=$(( ${test_seconds[$card]:-0} + secs ))
    test_runs[$card]=$(( ${test_runs[$card]:-0} + 1 ))
  done < "$run_log"
fi

for path in "$tasks"/[A-Z]-[0-9][0-9]*-*.md; do
    file="$(basename "$path")"
    [[ "$file" =~ ^([A-Z]-[0-9]{2,})-.+\.md$ ]] || continue
    id="${BASH_REMATCH[1]}"

    hashes="${code_commits[$id]:-}"
    count=0
    [ -z "$hashes" ] || { local_h="${hashes//[^,]/}"; count=$(( ${#local_h} + 1 )); }

    printf '%s\t%s\t%s\t%s\t%s\t%s\t%s\t%s\t%s\n' "$id" "${created[$path]:-}" "${closed[$path]:-}" "${commits[$path]:-0}" "$count" "$hashes" "${code_trailers[$id]:-}" "${test_seconds[$id]:-}" "${test_runs[$id]:-}"
done
