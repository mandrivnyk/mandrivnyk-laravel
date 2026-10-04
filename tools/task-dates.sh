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
# docs/ wrote no code, whatever its message opens with. An ID further along that line ("P-53. P-48 told ...")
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
# Before the card lines comes one comment line, `# built <ISO time> HEAD <short hash>`:
# when the file was made (P-81: the Розробка screen prints it). Readers skip lines
# that start with "#".
#
# Usage:
#
#   tools/task-dates.sh > /tmp/task-dates.tsv
#   docker compose exec app php artisan docs:tasks:report --dates=/tmp/task-dates.tsv
#
# The file is derived and is not committed; the report is. (Note: the app
# container sees the repository directory, not the host's /tmp: write the file
# inside the repository, e.g. storage/app/task-dates.tsv, which is ignored.)
set -euo pipefail

repo="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
tasks="docs/tasks"

cd "$repo"

# ID -> short hashes of the code commits about it (see the header)
declare -A code_commits=()
# ID -> their trailer entries (see the header)
declare -A code_trailers=()

# One trailer entry for a commit: <short hash>|<duration>|<agent>|<agent>...
trailer_entry() {
    local hash="$1" duration agents entry agent
    duration="$(git show -s --format='%(trailers:key=Duration,valueonly,unfold)' "$hash" | grep -m1 -v '^[[:space:]]*$' || true)"
    entry="${hash:0:7}|$(printf '%s' "$duration" | tr '\t|;' '   ' | sed -E 's/^[[:space:]]+|[[:space:]]+$//g')"
    while read -r agent; do
        [ -n "${agent//[[:space:]]/}" ] || continue
        entry="$entry|$(printf '%s' "$agent" | tr '\t|;' '   ' | sed -E 's/^[[:space:]]+|[[:space:]]+$//g')"
    done < <(git show -s --format='%(trailers:key=Agent,valueonly,unfold)' "$hash")
    printf '%s' "$entry"
}
# First line: when and on which commit the file was built. The screen prints it, so
# stale data carries its own date (ADR 0030); readers skip lines starting with "#".
#
# M-14: the stamp is written in one zone whoever built the file. Since the button exists
# this script runs both on the host and inside the container, and the container is on UTC:
# the same instant would read two hours apart, and pressing the button would look like it
# made the data older. TASK_DATES_TZ overrides it.
printf '# built %s HEAD %s\n' "$(TZ="${TASK_DATES_TZ:-Europe/Kyiv}" date +%Y-%m-%dT%H:%M:%S%:z)" "$(git rev-parse --short HEAD)"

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

while read -r hash; do
    first="$(git show -s --format=%b "$hash" | grep -m1 -v '^[[:space:]]*$' || true)"
    lead="${overrides[${hash:0:7}]:-}"
    [ -n "$lead" ] || lead="$(printf '%s' "$first" | grep -oE '^[A-Z]-[0-9]{2,}([[:space:]]*,[[:space:]]*[A-Z]-[0-9]{2,})*([^0-9]|$)' || true)"
    [ -n "$lead" ] || continue
    if git show --no-renames --name-only --format= "$hash" | grep -qvE '^docs/|^CLAUDE\.md$'; then
        entry="$(trailer_entry "$hash")"
        for cid in $(printf '%s' "$lead" | grep -oE '[A-Z]-[0-9]{2,}'); do
            case ",${code_commits[$cid]:-}," in *",${hash:0:7},"*) ;; *)
                code_commits[$cid]="${code_commits[$cid]:+${code_commits[$cid]},}${hash:0:7}"
                code_trailers[$cid]="${code_trailers[$cid]:+${code_trailers[$cid]};}$entry" ;;
            esac
        done
    fi
done < <(git log --no-merges --format=%H)

for path in "$tasks"/[A-Z]-[0-9][0-9]*-*.md; do
    file="$(basename "$path")"
    [[ "$file" =~ ^([A-Z]-[0-9]{2,})-.+\.md$ ]] || continue
    id="${BASH_REMATCH[1]}"

    created="$(git log --diff-filter=A --format=%as -- "$path" | tail -n 1)"
    commits="$(git log --format=%H -- "$path" | wc -l | tr -d ' ')"

    closed=""
    while read -r hash date; do
        if git show "$hash:$path" 2>/dev/null | grep -qE '^Статус:[[:space:]]*done'; then
            closed="$date"
            break
        fi
    done < <(git log --reverse --format='%H %as' -- "$path")

    hashes="${code_commits[$id]:-}"
    count=0
    [ -z "$hashes" ] || count="$(printf '%s\n' "$hashes" | tr ',' '\n' | wc -l | tr -d ' ')"

    printf '%s\t%s\t%s\t%s\t%s\t%s\t%s\n' "$id" "$created" "$closed" "$commits" "$count" "$hashes" "${code_trailers[$id]:-}"
done
