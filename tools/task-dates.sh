#!/usr/bin/env bash
# docs/tasks/M-03-tasks-report.md: dates of the task cards from git history.
#
# Runs on the HOST: the `app` container has no git, and the PHP command
# `docs:tasks:report` must not call it. Prints one line per card, tab-separated:
#
#   <ID> <date of the first commit that added the file> <date of the first commit
#   where the file has "Статус: done"> <number of commits touching the file>
#   <number of code commits about the card> <their short hashes, comma-separated>
#
# The third field is empty while the card is not closed. The last two fields are
# docs/tasks/M-06-check-against-repo.md: a "code commit about the card" is a
# commit that (a) STARTS the first non-empty line of its body with the card's ID
# (one or several IDs joined by commas: "P-52, P-53."), and (b) touches at least
# one file outside docs/. An ID further along that line ("P-53. P-48 told ...")
# or deeper in the body is a mention of a neighbour, not a commit about it. A
# commit with no ID in that place is invisible by design. Dates are YYYY-MM-DD
# (author date). Usage:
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
while read -r hash; do
    first="$(git show -s --format=%b "$hash" | grep -m1 -v '^[[:space:]]*$' || true)"
    lead="$(printf '%s' "$first" | grep -oE '^[A-Z]-[0-9]{2}([[:space:]]*,[[:space:]]*[A-Z]-[0-9]{2})*([^0-9]|$)' || true)"
    [ -n "$lead" ] || continue
    if git show --no-renames --name-only --format= "$hash" | grep -qv '^docs/'; then
        for cid in $(printf '%s' "$lead" | grep -oE '[A-Z]-[0-9]{2}'); do
            case ",${code_commits[$cid]:-}," in *",${hash:0:7},"*) ;; *)
                code_commits[$cid]="${code_commits[$cid]:+${code_commits[$cid]},}${hash:0:7}" ;;
            esac
        done
    fi
done < <(git log --no-merges --format=%H)

for path in "$tasks"/[A-Z]-[0-9][0-9]-*.md; do
    file="$(basename "$path")"
    id="${file:0:4}"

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

    printf '%s\t%s\t%s\t%s\t%s\t%s\n' "$id" "$created" "$closed" "$commits" "$count" "$hashes"
done
